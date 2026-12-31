<?php

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * M6 (contracts/api.md GET /dashboard): today's list, tenant timezone
 * window, tenant-scoped, staff role included.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['timezone' => 'UTC']);
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->service = Service::factory()->for($this->tenant)->create();
    $this->staff = Staff::factory()->for($this->tenant)->create();
    $this->client = Client::factory()->for($this->tenant)->create();
});

function appointmentToday(Tenant $tenant, Service $service, Staff $staff, Client $client, string $time = '10:00'): Appointment
{
    return Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
        'starts_at' => Carbon::today($tenant->timezone)->setTimeFromTimeString($time),
        'ends_at' => Carbon::today($tenant->timezone)->setTimeFromTimeString($time)->addMinutes(30),
    ]);
}

test('the dashboard lists only today\'s appointments in the tenant window', function (): void {
    $today = appointmentToday($this->tenant, $this->service, $this->staff, $this->client, '10:00');
    appointmentToday($this->tenant, $this->service, $this->staff, $this->client, '15:30');
    Appointment::factory()->for($this->tenant)->for($this->service)->for($this->staff, 'staff')->for($this->client)->create([
        'starts_at' => Carbon::tomorrow($this->tenant->timezone)->setTime(10, 0),
        'ends_at' => Carbon::tomorrow($this->tenant->timezone)->setTime(10, 30),
    ]);

    $this->actingAs($this->owner)->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('tenant.slug', $this->tenant->slug)
            ->has('today', 2)
            ->where('today.0.id', $today->id));
});

test('the dashboard day window follows the tenant timezone', function (): void {
    // Sydney is ahead of UTC: late-UTC yesterday evening is already Sydney
    // today, so it must appear in the Sydney tenant's today list.
    $tenant = Tenant::factory()->create(['timezone' => 'Australia/Sydney']);
    $owner = User::factory()->for($tenant)->owner()->create();
    $service = Service::factory()->for($tenant)->create();
    $staff = Staff::factory()->for($tenant)->create();
    $client = Client::factory()->for($tenant)->create();

    $appointment = Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
        'starts_at' => Carbon::now('Australia/Sydney')->startOfDay()->addHours(9)->utc(),
        'ends_at' => Carbon::now('Australia/Sydney')->startOfDay()->addHours(9)->addMinutes(30)->utc(),
    ]);

    $this->actingAs($owner)->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page->has('today', 1)->where('today.0.id', $appointment->id));
});

test('the dashboard hides other tenants\' appointments', function (): void {
    appointmentToday($this->tenant, $this->service, $this->staff, $this->client);

    $foreign = Tenant::factory()->create();
    $foreignService = Service::factory()->for($foreign)->create();
    $foreignStaff = Staff::factory()->for($foreign)->create();
    $foreignClient = Client::factory()->for($foreign)->create();
    appointmentToday($foreign, $foreignService, $foreignStaff, $foreignClient);

    $this->actingAs($this->owner)->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page->has('today', 1));
});

test('staff members see the dashboard too (owner + staff role)', function (): void {
    $staffUser = User::factory()->for($this->tenant)->create(); // Staff role

    appointmentToday($this->tenant, $this->service, $this->staff, $this->client);

    $this->actingAs($staffUser)->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page->has('today', 1));
});
