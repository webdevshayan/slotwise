<?php

use App\Enums\AppointmentStatus;
use App\Enums\ReminderChannel;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\AvailabilityRule;
use App\Models\Client;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * M7 (contracts/booking.md state machine + audit entry contract): legal
 * transitions write exactly one audit row with the listed action; illegal
 * transitions 422 TRANSITION_INVALID and write no audit row; reschedule
 * reuses the booking defense and retargets the reminder.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['timezone' => 'UTC']);
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->staffUser = User::factory()->for($this->tenant)->create(); // role Staff
    $this->service = Service::factory()->for($this->tenant)->create(['duration_min' => 60, 'buffer_min' => 10]);
    $this->staff = Staff::factory()->for($this->tenant)->create(['title' => 'Ada']);
    $this->client = Client::factory()->for($this->tenant)->create();

    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create([
        'weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00',
    ]);

    $this->day = CarbonImmutable::now()->next(CarbonInterface::MONDAY);
    $this->appointment = Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($this->client)->create([
        'starts_at' => $this->day->setTime(10, 0),
        'ends_at' => $this->day->setTime(11, 0),
    ]);
});

function auditsFor(int $appointmentId): Collection
{
    return AuditLog::withoutTenantScope()->where('subject_id', $appointmentId)->orderBy('id')->get();
}

test('owner can complete an appointment (booked → done)', function (): void {
    $this->actingAs($this->owner)->post("/appointments/{$this->appointment->id}/complete")->assertStatus(303);

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Done);

    $audits = auditsFor($this->appointment->id);
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->action)->toBe('appointment.completed')
        ->and($audits[0]->user_id)->toBe($this->owner->id)
        ->and($audits[0]->diff_json['before'])->toBe(['status' => 'booked'])
        ->and($audits[0]->diff_json['after'])->toBe(['status' => 'done'])
        ->and($audits[0]->diff_json['_actor'])->toBe('owner');
});

test('staff can cancel an appointment (booked → cancelled)', function (): void {
    $this->actingAs($this->staffUser)->post("/appointments/{$this->appointment->id}/cancel")->assertStatus(303);

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and(auditsFor($this->appointment->id)[0]->action)->toBe('appointment.cancelled')
        ->and(auditsFor($this->appointment->id)[0]->diff_json['_actor'])->toBe('staff');
});

test('owner can mark a no-show (booked → no_show)', function (): void {
    $this->actingAs($this->owner)->post("/appointments/{$this->appointment->id}/no-show")->assertStatus(303);

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::NoShow)
        ->and(auditsFor($this->appointment->id)[0]->action)->toBe('appointment.no_show');
});

test('terminal states reject every transition with 422 and no audit row', function (): void {
    foreach ([AppointmentStatus::Done, AppointmentStatus::Cancelled, AppointmentStatus::NoShow] as $terminal) {
        $this->appointment->update(['status' => $terminal]);
        $before = auditsFor($this->appointment->id)->count();

        foreach (['complete', 'cancel', 'no-show'] as $endpoint) {
            $this->actingAs($this->owner)->postJson("/appointments/{$this->appointment->id}/{$endpoint}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'TRANSITION_INVALID');
        }

        expect($this->appointment->fresh()->status)->toBe($terminal)
            ->and(auditsFor($this->appointment->id)->count())->toBe($before); // no audit row on failure
    }
});

test('reschedule updates the times, audits the diff and retargets the reminder', function (): void {
    Reminder::withoutTenantScope()->create([
        'tenant_id' => $this->tenant->id,
        'appointment_id' => $this->appointment->id,
        'channel' => ReminderChannel::Email,
        'scheduled_for' => $this->day->setTime(10, 0)->subDay(),
    ]);

    $this->actingAs($this->owner)->post("/appointments/{$this->appointment->id}/reschedule", [
        'starts_at' => $this->day->format('Y-m-d').' 13:10',
    ])->assertStatus(303);

    $fresh = $this->appointment->fresh();

    expect($fresh->status)->toBe(AppointmentStatus::Booked)
        ->and($fresh->starts_at->format('Y-m-d H:i'))->toBe($this->day->format('Y-m-d').' 13:10')
        ->and($fresh->ends_at->format('H:i'))->toBe('14:10');

    $audit = auditsFor($this->appointment->id)[0];
    expect($audit->action)->toBe('appointment.rescheduled')
        ->and($audit->diff_json['before']['starts_at'])->toBe($this->day->setTime(10, 0)->format('Y-m-d\TH:i:s\Z'))
        ->and($audit->diff_json['after']['starts_at'])->toBe($this->day->setTime(13, 10)->format('Y-m-d\TH:i:s\Z'))
        ->and($audit->diff_json['after']['ends_at'])->toBe($this->day->setTime(14, 10)->format('Y-m-d\TH:i:s\Z'));

    $reminders = Reminder::withoutTenantScope()->where('appointment_id', $this->appointment->id)->get();
    expect($reminders)->toHaveCount(1)
        ->and($reminders[0]->scheduled_for->format('Y-m-d H:i'))->toBe($fresh->starts_at->copy()->subDay()->format('Y-m-d H:i'));
});

test('rescheduling into an occupied slot is SLOT_TAKEN and changes nothing', function (): void {
    $otherClient = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($otherClient)->create([
        'starts_at' => $this->day->setTime(13, 0),
        'ends_at' => $this->day->setTime(14, 0),
    ]);

    $this->actingAs($this->owner)->postJson("/appointments/{$this->appointment->id}/reschedule", [
        'starts_at' => $this->day->format('Y-m-d').' 13:00',
    ])->assertStatus(422)->assertJsonPath('code', 'SLOT_TAKEN');

    expect($this->appointment->fresh()->starts_at->format('H:i'))->toBe('10:00')
        ->and(auditsFor($this->appointment->id))->toBeEmpty();
});

test('rescheduling a terminal appointment is TRANSITION_INVALID', function (): void {
    $this->appointment->update(['status' => AppointmentStatus::Cancelled]);

    $this->actingAs($this->owner)->postJson("/appointments/{$this->appointment->id}/reschedule", [
        'starts_at' => $this->day->format('Y-m-d').' 13:00',
    ])->assertStatus(422)->assertJsonPath('code', 'TRANSITION_INVALID');

    expect($this->appointment->fresh()->starts_at->format('H:i'))->toBe('10:00')
        ->and(auditsFor($this->appointment->id))->toBeEmpty();
});

test('the full lifecycle is reconstructable from audit_log', function (): void {
    $this->actingAs($this->owner)->post("/appointments/{$this->appointment->id}/reschedule", [
        'starts_at' => $this->day->format('Y-m-d').' 12:10',
    ]);
    $this->actingAs($this->owner)->post("/appointments/{$this->appointment->id}/complete");

    $actions = auditsFor($this->appointment->id)->pluck('action')->all();

    expect($actions)->toBe(['appointment.rescheduled', 'appointment.completed']);
});

test('a foreign-tenant appointment 404s on every transition (never leaks)', function (): void {
    $foreign = Tenant::factory()->create();
    $foreignAppointment = Appointment::factory()->for($foreign)
        ->for(Service::factory()->for($foreign)->create())
        ->for(Staff::factory()->for($foreign)->create(), 'staff')
        ->for(Client::factory()->for($foreign)->create())
        ->create();

    $this->actingAs($this->owner)->postJson("/appointments/{$foreignAppointment->id}/cancel")->assertNotFound();
    $this->actingAs($this->owner)->postJson("/appointments/{$foreignAppointment->id}/reschedule", [
        'starts_at' => $this->day->format('Y-m-d').' 12:00',
    ])->assertNotFound();

    expect($foreignAppointment->fresh()->status)->toBe(AppointmentStatus::Booked);
});

test('unauthenticated transition attempts are rejected', function (): void {
    $this->postJson("/appointments/{$this->appointment->id}/cancel")->assertStatus(401);
});
