<?php

use App\Models\AvailabilityRule;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Shared fixtures for the booking test suites (M4–M7). Plain functions —
 * Pest test files are not included when filtering, so helpers cannot live
 * inside sibling test files.
 */
function bookingDay(): CarbonImmutable
{
    // Any Monday is inside the seeded weekly template (09:00–17:00) and
    // always in the future.
    return CarbonImmutable::now()->next(CarbonInterface::MONDAY);
}

/**
 * Tenant + 30-minute service + staff with a Mon 09:00–17:00 template.
 *
 * @return array{0: Tenant, 1: Service, 2: Staff}
 */
function bookingFixture(?string $slug = null): array
{
    $tenant = Tenant::factory()->create(['slug' => $slug, 'timezone' => 'UTC']);
    $service = Service::factory()->for($tenant)->create([
        'name' => 'Consultation', 'duration_min' => 30, 'buffer_min' => 0, 'price' => 5000,
    ]);
    $staff = Staff::factory()->for($tenant)->create(['title' => 'Ada']);

    AvailabilityRule::factory()->for($tenant)->for($staff)->create([
        'weekday' => bookingDay()->dayOfWeek,
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
    ]);

    return [$tenant, $service, $staff];
}
