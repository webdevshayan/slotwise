<?php

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * M6 (contracts/api.md GET /calendar?week=): week calendar with pagination,
 * tenant timezone days, tenant-scoped.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['timezone' => 'UTC']);
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->service = Service::factory()->for($this->tenant)->create();
    $this->staff = Staff::factory()->for($this->tenant)->create();
    $this->client = Client::factory()->for($this->tenant)->create();
});

function calendarAppointment(Tenant $tenant, Service $service, Staff $staff, Client $client, Carbon $startsAt): Appointment
{
    return Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addMinutes(30),
    ]);
}

test('the calendar shows the current week with seven days', function (): void {
    $appointment = calendarAppointment($this->tenant, $this->service, $this->staff, $this->client,
        Carbon::now($this->tenant->timezone)->startOfWeek()->addDays(2)->setTime(10, 0)->utc());

    $this->actingAs($this->owner)->get('/calendar')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard/Calendar')
            ->where('week', 0)
            ->has('days', 7)
            ->where('days.2.appointments.0.id', $appointment->id));
});

test('week pagination moves the window forward', function (): void {
    $nextWeek = Carbon::now($this->tenant->timezone)->startOfWeek()->addWeeks(1)->addDays(2)->setTime(10, 0)->utc();

    $appointment = calendarAppointment($this->tenant, $this->service, $this->staff, $this->client, $nextWeek);

    $this->actingAs($this->owner)->get('/calendar')->assertOk()
        ->assertInertia(fn ($page) => $page->has('days', 7)->where('days.2.appointments', []));

    $this->actingAs($this->owner)->get('/calendar?week=1')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('week', 1)
            ->has('days', 7)
            ->where('days.2.appointments.0.id', $appointment->id)
            ->has('prevWeekUrl'));
});

test('the calendar is tenant-scoped', function (): void {
    calendarAppointment($this->tenant, $this->service, $this->staff, $this->client,
        Carbon::now($this->tenant->timezone)->startOfWeek()->addDays(1)->setTime(9, 0)->utc());

    $foreign = Tenant::factory()->create();
    calendarAppointment($foreign, Service::factory()->for($foreign)->create(), Staff::factory()->for($foreign)->create(),
        Client::factory()->for($foreign)->create(),
        Carbon::now()->startOfWeek()->addDays(1)->setTime(9, 0)->utc());

    $this->actingAs($this->owner)->get('/calendar')->assertOk()
        ->assertInertia(fn ($page) => $page->has('days.1.appointments', 1));
});
