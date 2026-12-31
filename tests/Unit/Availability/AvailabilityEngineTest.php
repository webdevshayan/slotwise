<?php

use App\Models\Appointment;
use App\Models\AvailabilityException;
use App\Models\AvailabilityRule;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Availability\AvailabilityEngine;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'UTC'));
    $this->engine = new AvailabilityEngine;
    $this->tenant = Tenant::factory()->create(['timezone' => 'UTC']);
    $this->staff = Staff::factory()->for($this->tenant)->create();
    // 2026-06-08 is a Monday; the rule follows the test date's weekday.
    $this->date = CarbonImmutable::parse('2026-06-08');
    $this->service = Service::factory()->for($this->tenant)->create([
        'duration_min' => 60,
        'buffer_min' => 0,
    ]);
    // Test helpers write via models; keep the write-path assertion satisfied.
    TenantContext::set($this->tenant->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
    TenantContext::forget();
});

function seedRule(Tenant $tenant, Staff $staff, int $weekday, string $start, string $end): AvailabilityRule
{
    return AvailabilityRule::factory()->for($tenant)->for($staff)->create([
        'weekday' => $weekday,
        'start_time' => $start,
        'end_time' => $end,
    ]);
}

function seedException(Tenant $tenant, Staff $staff, string $date, bool $isOff, ?array $window): AvailabilityException
{
    return AvailabilityException::factory()->for($tenant)->for($staff)->create([
        'date' => $date,
        'is_off' => $isOff,
        'custom_window' => $window,
    ]);
}

function seedBooking(Tenant $tenant, Staff $staff, string $startsAt, string $endsAt, int $serviceBuffer = 0): Appointment
{
    // The booked appointment carries its OWN service, so its buffer is
    // independent of the service under test (mirrors real data).
    $service = Service::factory()->for($tenant)->create(['duration_min' => 30, 'buffer_min' => $serviceBuffer]);
    $client = Client::factory()->for($tenant)->create();

    return Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
        'starts_at' => Carbon::parse($startsAt, 'UTC'),
        'ends_at' => Carbon::parse($endsAt, 'UTC'),
    ]);
}

test('a template-only day yields the full slot grid', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $this->date);

    expect($slots)->toBe(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00']);
});

test('a day-off exception yields no slots', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    seedException($this->tenant, $this->staff, $this->date->format('Y-m-d'), true, null);

    expect($this->engine->slots($this->tenant, $this->staff, $this->service, $this->date))->toBe([]);
});

test('a custom window with a lunch gap yields no slots inside the break', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    seedException($this->tenant, $this->staff, $this->date->format('Y-m-d'), false, [
        ['start' => '10:00:00', 'end' => '12:00:00'],
        ['start' => '13:00:00', 'end' => '15:00:00'],
    ]);

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $this->date);

    expect($slots)->toBe(['10:00', '11:00', '13:00', '14:00']);
});

test('a service buffer pushes the last slot past the window end', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    $this->service->update(['buffer_min' => 15]);

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $this->date);

    // The 16:00 slot would end at 17:15 (past the 17:00 window end with the
    // 15-minute buffer), so the grid stops at 15:00.
    expect($slots)->toBe(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00']);
});

test('a blackout exception takes precedence over a custom window', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    seedException($this->tenant, $this->staff, $this->date->format('Y-m-d'), true, [
        ['start' => '09:00:00', 'end' => '17:00:00'],
    ]);

    expect($this->engine->slots($this->tenant, $this->staff, $this->service, $this->date))->toBe([]);
});

test('booked appointments are subtracted as blocks plus their service buffer', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    seedBooking($this->tenant, $this->staff, '2026-06-08 10:00:00', '2026-06-08 11:00:00', 15);

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $this->date);

    expect($slots)->toBe(['09:00', '11:15', '12:15', '13:15', '14:15', '15:15']);
});

test('double-buffered adjacent appointments leave no bookable overlap', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');
    seedBooking($this->tenant, $this->staff, '2026-06-08 10:00:00', '2026-06-08 11:00:00', 15);
    $this->service->update(['buffer_min' => 30]);

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $this->date);

    expect($slots)->toBe(['11:15', '12:15', '13:15', '14:15', '15:15']);
});

test('a DST spring-forward window yields real-time slots only', function (): void {
    $nyTenant = Tenant::factory()->create(['timezone' => 'America/New_York']);
    $nyStaff = Staff::factory()->for($nyTenant)->create();
    $nyService = Service::factory()->for($nyTenant)->create(['duration_min' => 30, 'buffer_min' => 0]);
    $dstDate = CarbonImmutable::parse('2026-03-08'); // 02:00-03:00 local does not exist

    Carbon::setTestNow(Carbon::parse('2026-02-20 12:00:00', 'UTC')); // date must be inside the 30-day horizon
    seedRule($nyTenant, $nyStaff, $dstDate->dayOfWeek, '01:00:00', '03:00:00');

    $slots = $this->engine->slots($nyTenant, $nyStaff, $nyService, $dstDate);

    expect($slots)->toBe(['01:00', '01:30']);
});

test('a DST fall-back window yields a deterministic slot count', function (): void {
    $nyTenant = Tenant::factory()->create(['timezone' => 'America/New_York']);
    $nyStaff = Staff::factory()->for($nyTenant)->create();
    $nyService = Service::factory()->for($nyTenant)->create(['duration_min' => 30, 'buffer_min' => 0]);
    $dstDate = CarbonImmutable::parse('2026-11-01'); // 01:00-02:00 local occurs twice

    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC')); // date must be inside the 30-day horizon
    seedRule($nyTenant, $nyStaff, $dstDate->dayOfWeek, '00:30:00', '02:00:00');

    $slots = $this->engine->slots($nyTenant, $nyStaff, $nyService, $dstDate);

    expect($slots)->toHaveCount(5);
});

test('slots in the past are dropped', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');

    // Freeze "now" mid-day: slots at or before 10:00 UTC are history.
    Carbon::setTestNow(Carbon::parse('2026-06-08 10:00:00', 'UTC'));
    $today = CarbonImmutable::parse('2026-06-08');
    AvailabilityRule::query()->where('staff_id', $this->staff->id)->update(['weekday' => $today->dayOfWeek]);

    $slots = $this->engine->slots($this->tenant, $this->staff, $this->service, $today);

    expect($slots)->toBe(['11:00', '12:00', '13:00', '14:00', '15:00', '16:00']);
});

test('dates beyond the booking horizon yield no slots', function (): void {
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '09:00:00', '17:00:00');

    $far = CarbonImmutable::parse('2026-08-15'); // > 30 days past "now" (2026-06-01)

    expect($this->engine->slots($this->tenant, $this->staff, $this->service, $far))->toBe([]);
});

test('days without a rule or exception yield no slots', function (): void {
    // No rule seeded at all.
    expect($this->engine->slots($this->tenant, $this->staff, $this->service, $this->date))->toBe([]);
});

test('an inverted window in the data layer yields no slots (defensive)', function (): void {
    // Simulate corrupt data bypassing validation: end <= start.
    seedRule($this->tenant, $this->staff, $this->date->dayOfWeek, '17:00:00', '09:00:00');

    expect($this->engine->slots($this->tenant, $this->staff, $this->service, $this->date))->toBe([]);
});
