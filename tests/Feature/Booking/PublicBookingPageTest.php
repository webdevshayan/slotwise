<?php

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * M4 (contracts/api.md public routes, contracts/booking.md slot semantics):
 * the /{slug} page, props scoping and the slot list endpoint.
 */
beforeEach(function (): void {
    Cache::flush(); // rate limiter state is cache-backed; keep tests independent
});

test('the public booking page renders with tenant branding and catalog', function (): void {
    [$tenant, $service, $staff] = bookingFixture('page-salon');

    $this->get('/page-salon')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Public/Booking')
            ->where('tenant.name', $tenant->name)
            ->where('tenant.slug', 'page-salon')
            ->has('services', 1)
            ->where('services.0.name', 'Consultation')
            ->has('staff', 1)
            ->where('staff.0.title', 'Ada')
            ->where('bookUrl', route('public.booking.store', ['slug' => 'page-salon'])));
});

test('an unknown slug 404s', function (): void {
    $this->get('/no-such-tenant')->assertNotFound();
    $this->getJson('/no-such-tenant')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

test('page props contain only the resolved tenant rows', function (): void {
    [$tenant] = bookingFixture('mine-salon');
    $foreign = Tenant::factory()->create();
    Service::factory()->for($foreign)->create(['name' => 'Foreign Service']);
    Staff::factory()->for($foreign)->create(['title' => 'Foreigner']);

    $this->get('/mine-salon')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('services', 1)
            ->has('staff', 1)
            ->where('services.0.name', 'Consultation'));
});

test('the slots endpoint returns the computed grid for the window', function (): void {
    [$tenant, $service, $staff] = bookingFixture('slots-salon');

    $this->getJson('/slots-salon/slots?service_id='.$service->id.'&staff_id='.$staff->id.'&date='.bookingDay()->format('Y-m-d'))
        ->assertOk()
        ->assertJsonPath('slots.0', '09:00')
        ->assertJsonPath('slots.15', '16:30')
        ->assertJsonCount(16, 'slots');
});

test('the slots endpoint drops booked blocks from the grid', function (): void {
    [$tenant, $service, $staff] = bookingFixture('blocks-salon');
    $client = Client::factory()->for($tenant)->create();
    Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
        'starts_at' => bookingDay()->setTime(10, 0),
        'ends_at' => bookingDay()->setTime(10, 30),
    ]);

    $slots = $this->getJson('/blocks-salon/slots?service_id='.$service->id.'&staff_id='.$staff->id.'&date='.bookingDay()->format('Y-m-d'))
        ->assertOk()->json('slots');

    expect($slots)->not->toContain('10:00')
        ->and($slots)->toContain('09:30')
        ->and($slots)->toContain('11:00');
});

test('the slots endpoint validates its query params (422 VALIDATION)', function (): void {
    [$tenant, $service, $staff] = bookingFixture('slotval-salon');

    $this->getJson('/slotval-salon/slots?service_id='.$service->id.'&staff_id='.$staff->id.'&date=not-a-date')
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION');
});

test('the slots endpoint 404s foreign service or staff ids', function (): void {
    [$tenant, $service, $staff] = bookingFixture('scoped-salon');
    $foreign = Tenant::factory()->create();
    $foreignService = Service::factory()->for($foreign)->create();
    $foreignStaff = Staff::factory()->for($foreign)->create();

    $this->getJson('/scoped-salon/slots?service_id='.$foreignService->id.'&staff_id='.$staff->id.'&date='.bookingDay()->format('Y-m-d'))
        ->assertNotFound();
    $this->getJson('/scoped-salon/slots?service_id='.$service->id.'&staff_id='.$foreignStaff->id.'&date='.bookingDay()->format('Y-m-d'))
        ->assertNotFound();
});

test('public GETs are throttled at 60/min/IP (contracts/api.md)', function (): void {
    bookingFixture('throttle-salon');

    for ($i = 0; $i < 60; $i++) {
        $this->get('/throttle-salon')->assertOk();
    }

    $this->getJson('/throttle-salon')
        ->assertStatus(429)
        ->assertJsonPath('code', 'RATE_LIMITED')
        ->assertHeader('Retry-After');
});
