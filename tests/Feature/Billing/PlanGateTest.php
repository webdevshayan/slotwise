<?php

use App\Enums\TenantPlan;
use App\Exceptions\PlanLimitedException;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Billing\PlanGate;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * M9 gate: one test per cell of the gating matrix (contracts/billing.md).
 * Trial tenants grant Starter-level features; expired trial + no
 * subscription degrades to none; Pro is unlimited. TenantContext mirrors
 * the request context the gate always runs in.
 */
function gatedTenant(array $attributes = []): Tenant
{
    $tenant = Tenant::factory()->create($attributes);
    TenantContext::set($tenant->id);

    return $tenant;
}

afterEach(function (): void {
    TenantContext::forget();
});

test('an expired trial with no subscription degrades to none and blocks everything', function (): void {
    $tenant = gatedTenant([
        'plan' => TenantPlan::None,
        'trial_ends_at' => now()->subDay(),
    ]);

    expect(PlanGate::effectivePlan($tenant))->toBe(TenantPlan::None)
        ->and(PlanGate::staffSeatAvailable($tenant))->toBeFalse()
        ->and(PlanGate::appointmentCapacityAvailable($tenant))->toBeFalse()
        ->and(PlanGate::remindersEnabled($tenant))->toBeFalse()
        ->and(PlanGate::publicBookingEnabled($tenant))->toBeFalse();
});

test('a tenant with no plan and a live trial behaves as Starter', function (): void {
    $tenant = gatedTenant([
        'plan' => TenantPlan::None,
        'trial_ends_at' => now()->addDays(5),
    ]);

    expect(PlanGate::effectivePlan($tenant))->toBe(TenantPlan::Starter)
        ->and(PlanGate::staffSeatAvailable($tenant))->toBeTrue()
        ->and(PlanGate::appointmentCapacityAvailable($tenant))->toBeTrue()
        ->and(PlanGate::publicBookingEnabled($tenant))->toBeTrue()
        ->and(PlanGate::remindersEnabled($tenant))->toBeFalse();
});

test('a Starter tenant blocks the 4th staff seat but allows three', function (): void {
    $tenant = gatedTenant(['plan' => TenantPlan::Starter]);

    foreach (range(1, 2) as $ignored) {
        Staff::factory()->for($tenant)->create();
    }

    expect(PlanGate::staffSeatAvailable($tenant))->toBeTrue();

    Staff::factory()->for($tenant)->create(); // third seat fills the cap

    expect(PlanGate::staffSeatAvailable($tenant))->toBeFalse();
    expect(fn (): bool => (PlanGate::assert($tenant, PlanGate::CAPABILITY_STAFF_SEATS) ?? true))
        ->toThrow(PlanLimitedException::class);
});

test('a Starter tenant blocks the 201st appointment of the month', function (): void {
    $tenant = gatedTenant(['plan' => TenantPlan::Starter]);
    fillMonthlyAppointments($tenant, 199);

    expect(PlanGate::appointmentCapacityAvailable($tenant))->toBeTrue();

    fillMonthlyAppointments($tenant, 1); // 200th fills the cap

    expect(PlanGate::appointmentCapacityAvailable($tenant))->toBeFalse();
    expect(fn (): bool => (PlanGate::assert($tenant, PlanGate::CAPABILITY_APPOINTMENT_CAPACITY) ?? true))
        ->toThrow(PlanLimitedException::class);
});

test('a Pro tenant is unlimited in seats and appointments and sends reminders', function (): void {
    $tenant = gatedTenant(['plan' => TenantPlan::Pro]);
    fillMonthlyAppointments($tenant, 210);

    foreach (range(1, 4) as $ignored) {
        Staff::factory()->for($tenant)->create();
    }

    expect(PlanGate::staffSeatAvailable($tenant))->toBeTrue()
        ->and(PlanGate::appointmentCapacityAvailable($tenant))->toBeTrue()
        ->and(PlanGate::remindersEnabled($tenant))->toBeTrue()
        ->and(PlanGate::publicBookingEnabled($tenant))->toBeTrue();
});

test('an expired trial tenant still sees existing data but booking is blocked', function (): void {
    // Graceful degradation per contracts/billing.md: no data deleted, the
    // public page shows a banner (publicBookingEnabled false) while the
    // dashboard keeps working.
    $tenant = gatedTenant([
        'plan' => TenantPlan::None,
        'trial_ends_at' => now()->subDay(),
    ]);

    Service::factory()->for($tenant)->create();

    expect($tenant->services()->count())->toBe(1)
        ->and(PlanGate::publicBookingEnabled($tenant))->toBeFalse();
});

test('assert rejects unknown capabilities loudly', function (): void {
    $tenant = gatedTenant();

    expect(fn (): bool => (PlanGate::assert($tenant, 'teleportation') ?? true))
        ->toThrow(InvalidArgumentException::class);
});

test('the plan.allows alias routes gate through EnsurePlanAllows (403 PLAN_LIMITED envelope)', function (): void {
    $tenant = gatedTenant(['plan' => TenantPlan::None, 'trial_ends_at' => now()->subDay()]);

    Route::get('/plan-gate-probe', static fn (): string => 'ok')
        ->middleware('plan.allows:staff_seats');

    $route = Route::getRoutes()->match(Request::create('/plan-gate-probe'));
    expect($route->gatherMiddleware())->toContain('plan.allows:staff_seats');

    $response = $this->getJson('/plan-gate-probe');

    expect($response->status())->toBe(403)
        ->and($response->json('code'))->toBe('PLAN_LIMITED')
        ->and($response->json('error'))->toContain('staff seats');
});

test('EnsurePlanAllows passes through when the plan allows the capability', function (): void {
    gatedTenant(['plan' => TenantPlan::Pro]);

    Route::get('/plan-gate-probe', static fn (): string => 'ok')
        ->middleware('plan.allows:staff_seats');

    $this->get('/plan-gate-probe')->assertOk();
});

/**
 * Fills the tenant's month with N appointments (unique starts_at instants
 * within the composite unique index).
 */
function fillMonthlyAppointments(Tenant $tenant, int $count): void
{
    $service = Service::factory()->for($tenant)->create();
    $staff = Staff::factory()->for($tenant)->create();
    $client = Client::factory()->for($tenant)->create();

    $base = now()->startOfMonth()->addHours(9);
    foreach (range(1, $count) as $offset) {
        Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create([
            'starts_at' => $base->copy()->addHours($offset),
            'ends_at' => $base->copy()->addHours($offset)->addMinutes(30),
        ]);
    }
}
