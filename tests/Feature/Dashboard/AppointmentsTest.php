<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\AvailabilityRule;
use App\Models\Client;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * M6/M5 (contracts/api.md app routes): the filtered appointments index and
 * dashboard booking — the SLOT_TAKEN path identical to public booking.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['timezone' => 'UTC']);
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->service = Service::factory()->for($this->tenant)->create(['duration_min' => 30, 'buffer_min' => 0]);
    $this->staff = Staff::factory()->for($this->tenant)->create();
    $this->client = Client::factory()->for($this->tenant)->create();

    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create([
        'weekday' => CarbonInterface::MONDAY,
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
    ]);

    $this->payload = [
        'service_id' => $this->service->id,
        'staff_id' => $this->staff->id,
        'starts_at' => Carbon::now()->next(CarbonInterface::MONDAY)->format('Y-m-d').' 10:00',
        'client' => ['name' => 'New Walk-in', 'email' => 'walkin@example.test', 'phone' => '555-0199'],
    ];
});

test('the appointments index filters by date window, staff and status', function (): void {
    $inWindow = Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($this->client)->create([
        'starts_at' => Carbon::today()->setTime(10, 0),
        'ends_at' => Carbon::today()->setTime(10, 30),
    ]);
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($this->client)->create([
        'starts_at' => Carbon::today()->addDays(5)->setTime(10, 0),
        'ends_at' => Carbon::today()->addDays(5)->setTime(10, 30),
    ]);

    $otherStaff = Staff::factory()->for($this->tenant)->create();
    $cancelled = Appointment::factory()->for($this->tenant)->for($this->service)->for($otherStaff, 'staff')->for($this->client)->create([
        'starts_at' => Carbon::today()->setTime(12, 0),
        'ends_at' => Carbon::today()->setTime(12, 30),
        'status' => AppointmentStatus::Cancelled,
    ]);

    $this->actingAs($this->owner)->get('/appointments?from='.Carbon::today()->format('Y-m-d').'&to='.Carbon::today()->format('Y-m-d').'&status=booked')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard/Appointments/Index')
            ->has('appointments.data', 1)
            ->where('appointments.data.0.id', $inWindow->id));

    $this->actingAs($this->owner)->get('/appointments?status=cancelled')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('appointments.data', 1)->where('appointments.data.0.id', $cancelled->id));

    $this->actingAs($this->owner)->get('/appointments?staff_id='.$otherStaff->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('appointments.data', 1)->where('appointments.data.0.id', $cancelled->id));
});

test('dashboard booking creates the appointment and client like public booking', function (): void {
    $this->actingAs($this->owner)->postJson('/appointments', $this->payload)
        ->assertCreated()
        ->assertJsonStructure(['appointment_id']);

    expect(Appointment::withoutTenantScope()->count())->toBe(1)
        ->and(Client::withoutTenantScope()->count())->toBe(2) // the fixture client + the walk-in
        ->and(AuditLog::withoutTenantScope()->where('action', 'appointment.booked')->count())->toBe(1)
        ->and(Reminder::withoutTenantScope()->count())->toBe(1);

    $audit = AuditLog::withoutTenantScope()->where('action', 'appointment.booked')->first();
    expect($audit->user_id)->toBe($this->owner->id)
        ->and($audit->diff_json['_actor'])->toBe('owner');
});

test('dashboard booking can attach an existing tenant client', function (): void {
    $this->actingAs($this->owner)->postJson('/appointments', array_merge($this->payload, [
        'client_id' => $this->client->id,
        'client' => null,
    ]))->assertCreated();

    expect(Appointment::withoutTenantScope()->first()->client_id)->toBe($this->client->id)
        ->and(Client::withoutTenantScope()->count())->toBe(1);
});

test('dashboard booking hits the same SLOT_TAKEN path as public booking', function (): void {
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($this->client)->create([
        'starts_at' => Carbon::now()->next(CarbonInterface::MONDAY)->setTime(10, 0),
        'ends_at' => Carbon::now()->next(CarbonInterface::MONDAY)->setTime(10, 30),
    ]);

    $this->actingAs($this->owner)->postJson('/appointments', $this->payload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'SLOT_TAKEN')
        ->assertJsonPath('error', 'That slot was just taken — pick another.');

    expect(Appointment::withoutTenantScope()->count())->toBe(1);
});

test('the appointments index is tenant-scoped', function (): void {
    $foreign = Tenant::factory()->create();
    Appointment::factory()->for($foreign)->for(Service::factory()->for($foreign)->create())
        ->for(Staff::factory()->for($foreign)->create(), 'staff')
        ->for(Client::factory()->for($foreign)->create())->create();

    $this->actingAs($this->owner)->get('/appointments')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('appointments.data', 0));
});
