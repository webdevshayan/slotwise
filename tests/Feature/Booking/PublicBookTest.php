<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * M5 (contracts/booking.md): POST /{slug}/book — happy path, client
 * get-or-create, audit + reminder rows, SLOT_TAKEN via layers b and c,
 * validation and the 5/min/IP throttle.
 */
beforeEach(function (): void {
    Cache::flush(); // rate limiter state is cache-backed; keep tests independent

    [$this->tenant, $this->service, $this->staff] = bookingFixture('book-salon');
    $this->day = bookingDay();
    $this->payload = [
        'service_id' => $this->service->id,
        'staff_id' => $this->staff->id,
        'starts_at' => $this->day->format('Y-m-d').' 10:00',
        'client' => ['name' => 'Jane Doe', 'email' => 'jane@example.test', 'phone' => '555-0100'],
        'notes' => 'Prefers the window seat.',
    ];
});

test('a visitor can book an open slot and gets a signed confirmation link', function (): void {
    $response = $this->postJson('/book-salon/book', $this->payload);

    $response->assertCreated()->assertJsonStructure(['appointment_id', 'confirm_url']);

    $appointment = Appointment::withoutTenantScope()->findOrFail($response->json('appointment_id'));

    expect($appointment->status)->toBe(AppointmentStatus::Booked)
        ->and($appointment->source)->toBe(AppointmentSource::Public)
        ->and($appointment->starts_at->format('Y-m-d H:i'))->toBe($this->day->format('Y-m-d').' 10:00')
        ->and($appointment->ends_at->format('H:i'))->toBe('10:30')
        ->and($response->json('confirm_url'))->toContain('/book-salon/appointments/'.$appointment->id)
        ->and($response->json('confirm_url'))->toContain('signature=');

    $client = Client::withoutTenantScope()->find($appointment->client_id);
    expect($client?->email)->toBe('jane@example.test')
        ->and($client->notes_encrypted)->toBe('Prefers the window seat.');
});

test('booking writes the audit row and the reminder row', function (): void {
    $appointmentId = $this->postJson('/book-salon/book', $this->payload)->json('appointment_id');
    $appointment = Appointment::withoutTenantScope()->findOrFail($appointmentId);

    $audit = AuditLog::withoutTenantScope()->where('subject_id', $appointment->id)->get();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('appointment.booked')
        ->and($audit[0]->subject_type)->toBe('appointment')
        ->and($audit[0]->user_id)->toBeNull()
        ->and($audit[0]->diff_json['_actor'])->toBe('client')
        ->and($audit[0]->diff_json['after']['status'])->toBe('booked');

    $reminder = Reminder::withoutTenantScope()->where('appointment_id', $appointment->id)->firstOrFail();

    expect($reminder->channel->value)->toBe('email')
        ->and($reminder->sent_at)->toBeNull()
        ->and($reminder->scheduled_for->format('Y-m-d H:i'))->toBe($appointment->starts_at->copy()->subDay()->format('Y-m-d H:i')); // -24h
});

test('a repeat visitor reuses the client record matched by email', function (): void {
    $first = $this->postJson('/book-salon/book', $this->payload)->json('appointment_id');
    $second = $this->postJson('/book-salon/book', array_merge($this->payload, [
        'starts_at' => $this->day->format('Y-m-d').' 11:00',
    ]))->json('appointment_id');

    expect(Client::withoutTenantScope()->count())->toBe(1)
        ->and(Appointment::withoutTenantScope()->find($first)?->client_id)
        ->toBe(Appointment::withoutTenantScope()->find($second)?->client_id);
});

test('a slot not on the computed grid is rejected as VALIDATION', function (): void {
    $this->postJson('/book-salon/book', array_merge($this->payload, [
        'starts_at' => $this->day->format('Y-m-d').' 10:07',
    ]))->assertStatus(422)->assertJsonPath('code', 'VALIDATION');

    $this->postJson('/book-salon/book', array_merge($this->payload, [
        'starts_at' => $this->day->subDays(3)->format('Y-m-d').' 10:00',
    ]))->assertStatus(422); // past — dropped by the engine

    expect(Appointment::withoutTenantScope()->count())->toBe(0);
});

test('a service or staff id from another tenant 404s (never books)', function (): void {
    $foreign = Tenant::factory()->create();
    $foreignService = Service::factory()->for($foreign)->create();
    $foreignStaff = Staff::factory()->for($foreign)->create();

    $this->postJson('/book-salon/book', array_merge($this->payload, ['service_id' => $foreignService->id]))->assertNotFound();
    $this->postJson('/book-salon/book', array_merge($this->payload, ['staff_id' => $foreignStaff->id]))->assertNotFound();

    expect(Appointment::withoutTenantScope()->count())->toBe(0);
});

test('an occupied slot returns the friendly SLOT_TAKEN 422 (layer b)', function (): void {
    $client = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($client)->create([
        'starts_at' => $this->day->setTime(10, 0),
        'ends_at' => $this->day->setTime(10, 30),
    ]);

    $response = $this->postJson('/book-salon/book', $this->payload);

    $response->assertStatus(422)
        ->assertJsonPath('code', 'SLOT_TAKEN')
        ->assertJsonPath('error', 'That slot was just taken — pick another.');

    expect(Appointment::withoutTenantScope()->where('status', AppointmentStatus::Booked)->count())->toBe(1)
        ->and(AuditLog::withoutTenantScope()->where('action', 'appointment.booked')->count())->toBe(0)
        ->and(Reminder::withoutTenantScope()->count())->toBe(0);
});

test('the composite-unique catch maps to SLOT_TAKEN (layer c)', function (): void {
    // The engine ignores non-booked rows, so a cancelled appointment at the
    // same instant only collides at the unique index — the exact-instant
    // re-booking trade-off documented in contracts/data.md.
    $client = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($client)->create([
        'starts_at' => $this->day->setTime(10, 0),
        'ends_at' => $this->day->setTime(10, 30),
        'status' => AppointmentStatus::Cancelled,
    ]);

    $this->postJson('/book-salon/book', $this->payload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'SLOT_TAKEN')
        ->assertJsonPath('error', 'That slot was just taken — pick another.');

    expect(AuditLog::withoutTenantScope()->where('action', 'appointment.booked')->count())->toBe(0)
        ->and(Reminder::withoutTenantScope()->count())->toBe(0);
});

test('the 6th booking request within a minute is 429 RATE_LIMITED', function (): void {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/book-salon/book', array_merge($this->payload, [
            'starts_at' => $this->day->format('Y-m-d').' '.sprintf('%02d:00', 10 + $i),
        ]))->assertCreated();
    }

    $this->postJson('/book-salon/book', array_merge($this->payload, [
        'starts_at' => $this->day->format('Y-m-d').' 15:00',
    ]))
        ->assertStatus(429)
        ->assertJsonPath('code', 'RATE_LIMITED')
        ->assertHeader('Retry-After');

    expect(Appointment::withoutTenantScope()->count())->toBe(5);
});
