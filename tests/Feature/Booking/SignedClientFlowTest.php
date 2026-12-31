<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\AvailabilityRule;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * M6/M7 client-facing flows (contracts/api.md public routes, contracts/
 * tenancy.md signed-URL policy): the signed confirmation page with
 * cancel/reschedule actions, tamper/expiry rejection, cross-tenant 404.
 */
beforeEach(function (): void {
    Cache::flush();

    $this->tenant = Tenant::factory()->create(['slug' => 'signed-salon', 'timezone' => 'UTC']);
    $this->service = Service::factory()->for($this->tenant)->create(['duration_min' => 30, 'buffer_min' => 0]);
    $this->staff = Staff::factory()->for($this->tenant)->create(['title' => 'Ada']);
    $client = Client::factory()->for($this->tenant)->create(['name' => 'Wanda']);

    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create([
        'weekday' => bookingDay()->dayOfWeek,
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
    ]);

    $this->day = bookingDay();
    $this->appointment = Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($client)->create([
        'starts_at' => $this->day->setTime(10, 0),
        'ends_at' => $this->day->setTime(10, 30),
    ]);
});

function signedConfirmationUrl(Tenant $tenant, Appointment $appointment, $expiry = null): string
{
    return URL::temporarySignedRoute(
        'public.appointments.show',
        $expiry ?? now()->addMinutes(60),
        ['slug' => $tenant->slug, 'appointment' => $appointment->id],
    );
}

test('the signed confirmation page renders with cancel and reschedule links', function (): void {
    $this->get(signedConfirmationUrl($this->tenant, $this->appointment))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Public/Confirmation')
            ->where('tenant.slug', 'signed-salon')
            ->where('appointment.id', $this->appointment->id)
            ->where('appointment.status', 'booked')
            ->where('appointment.service_name', $this->service->name)
            ->has('cancelUrl')
            ->has('rescheduleUrl'));
});

test('a tampered signature is rejected with 403 SIGNATURE_INVALID', function (): void {
    $url = signedConfirmationUrl($this->tenant, $this->appointment).'&signature=tampered';

    $this->getJson($url)
        ->assertStatus(403)
        ->assertJsonPath('code', 'SIGNATURE_INVALID');
});

test('an expired signed URL is rejected', function (): void {
    $expired = signedConfirmationUrl($this->tenant, $this->appointment, now()->subMinutes(5));

    $this->getJson($expired)
        ->assertStatus(403)
        ->assertJsonPath('code', 'SIGNATURE_INVALID');
});

test('a client can cancel from the signed link', function (): void {
    $cancelUrl = URL::temporarySignedRoute('public.appointments.cancel', now()->addMinutes(30), [
        'slug' => $this->tenant->slug, 'appointment' => $this->appointment->id,
    ]);

    $response = $this->post($cancelUrl);

    $response->assertStatus(303);
    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Cancelled);

    $audit = AuditLog::withoutTenantScope()->where('subject_id', $this->appointment->id)->firstOrFail();
    expect($audit->action)->toBe('appointment.cancelled')
        ->and($audit->user_id)->toBeNull()
        ->and($audit->diff_json['_actor'])->toBe('client');
});

test('a client can reschedule from the signed link', function (): void {
    $rescheduleUrl = URL::temporarySignedRoute('public.appointments.reschedule', now()->addMinutes(30), [
        'slug' => $this->tenant->slug, 'appointment' => $this->appointment->id,
    ]);

    $response = $this->post($rescheduleUrl, ['starts_at' => $this->day->format('Y-m-d').' 11:00']);

    $response->assertStatus(303);
    expect($this->appointment->fresh()->starts_at->format('H:i'))->toBe('11:00')
        ->and($this->appointment->fresh()->status)->toBe(AppointmentStatus::Booked);

    $audit = AuditLog::withoutTenantScope()->where('subject_id', $this->appointment->id)->firstOrFail();
    expect($audit->action)->toBe('appointment.rescheduled')
        ->and($audit->diff_json['_actor'])->toBe('client');
});

test('an unsigned cancel POST is rejected', function (): void {
    $this->postJson('/signed-salon/appointments/'.$this->appointment->id.'/cancel')
        ->assertStatus(403)
        ->assertJsonPath('code', 'SIGNATURE_INVALID');

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Booked);
});

test('a foreign appointment id behind this tenant\'s slug never resolves', function (): void {
    // A validly-signed URL pairing THIS tenant's slug with ANOTHER tenant's
    // appointment id (only signable by the app itself) must 404 through the
    // tenant-scoped binding — the data must not resolve, signature or not.
    $foreign = Tenant::factory()->create(['slug' => 'other-salon']);
    $foreignService = Service::factory()->for($foreign)->create();
    $foreignStaff = Staff::factory()->for($foreign)->create();
    $foreignAppointment = Appointment::factory()->for($foreign)->for($foreignService)->for($foreignStaff, 'staff')
        ->for(Client::factory()->for($foreign)->create())->create();

    $forged = URL::temporarySignedRoute('public.appointments.cancel', now()->addMinutes(30), [
        'slug' => 'signed-salon', 'appointment' => $foreignAppointment->id,
    ]);

    $this->postJson($forged)->assertNotFound();

    expect($foreignAppointment->fresh()->status)->toBe(AppointmentStatus::Booked);
});

test('cancelling an already-cancelled appointment is TRANSITION_INVALID', function (): void {
    $this->appointment->update(['status' => AppointmentStatus::Cancelled]);

    $cancelUrl = URL::temporarySignedRoute('public.appointments.cancel', now()->addMinutes(30), [
        'slug' => $this->tenant->slug, 'appointment' => $this->appointment->id,
    ]);

    $this->postJson($cancelUrl)->assertStatus(422)->assertJsonPath('code', 'TRANSITION_INVALID');
});

test('rescheduling a client link into a taken slot is SLOT_TAKEN', function (): void {
    $other = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($other)->create([
        'starts_at' => $this->day->setTime(11, 0),
        'ends_at' => $this->day->setTime(11, 30),
    ]);

    $rescheduleUrl = URL::temporarySignedRoute('public.appointments.reschedule', now()->addMinutes(30), [
        'slug' => $this->tenant->slug, 'appointment' => $this->appointment->id,
    ]);

    $this->postJson($rescheduleUrl, ['starts_at' => $this->day->format('Y-m-d').' 11:00'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'SLOT_TAKEN');

    expect($this->appointment->fresh()->starts_at->format('H:i'))->toBe('10:00');
});

test('signed cancel actions are throttled at 10/min/IP', function (): void {
    $url = URL::temporarySignedRoute('public.appointments.cancel', now()->addMinutes(30), [
        'slug' => $this->tenant->slug, 'appointment' => $this->appointment->id,
    ]);

    for ($i = 0; $i < 10; $i++) {
        $this->post($url); // first cancels (303); the rest 422 but all count against the limiter
    }

    $this->postJson($url)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
});
