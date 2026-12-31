<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function countFor(string $table, int $tenantId): int
{
    return DB::table($table)->where('tenant_id', $tenantId)->count();
}

test('DatabaseSeeder delegates to onboarding: owner is tenant-scoped with demo data', function (): void {
    $this->seed(DatabaseSeeder::class);

    $owner = User::query()->where('email', 'owner@demo.test')->firstOrFail();

    expect($owner->tenant_id)->not->toBeNull()
        ->and($owner->role)->toBe(UserRole::Owner)
        ->and(countFor('services', $owner->tenant_id))->toBe(config('slotwise.demo.service_count'))
        ->and(countFor('appointments', $owner->tenant_id))->toBe(config('slotwise.demo.appointment_count'));
});

test('tenant:seed-demo seeds the full demo dataset for the first tenant', function (): void {
    $tenant = Tenant::factory()->create();

    $exitCode = Artisan::call('tenant:seed-demo');

    expect($exitCode)->toBe(0)
        ->and(countFor('services', $tenant->id))->toBe(config('slotwise.demo.service_count'))
        ->and(countFor('staff', $tenant->id))->toBe(config('slotwise.demo.staff_count'))
        ->and(countFor('clients', $tenant->id))->toBe(config('slotwise.demo.client_count'))
        ->and(countFor('appointments', $tenant->id))->toBe(config('slotwise.demo.appointment_count'));
});

test('tenant:seed-demo targets a tenant by slug', function (): void {
    $target = Tenant::factory()->create(['slug' => 'target-salon']);
    $other = Tenant::factory()->create();

    $exitCode = Artisan::call('tenant:seed-demo', ['tenant' => 'target-salon']);

    expect($exitCode)->toBe(0)
        ->and(countFor('services', $target->id))->toBe(config('slotwise.demo.service_count'))
        ->and(countFor('services', $other->id))->toBe(0);
});

test('tenant:seed-demo is re-runnable without unique violations', function (): void {
    $tenant = Tenant::factory()->create();

    Artisan::call('tenant:seed-demo');
    $exitCode = Artisan::call('tenant:seed-demo');

    expect($exitCode)->toBe(0)
        ->and(countFor('services', $tenant->id))->toBe(config('slotwise.demo.service_count'))
        ->and(countFor('appointments', $tenant->id))->toBe(config('slotwise.demo.appointment_count'));
});

test('seeded demo appointments are strictly in the future', function (): void {
    $tenant = Tenant::factory()->create();

    Artisan::call('tenant:seed-demo');

    $appointments = Appointment::withoutTenantScope()->where('tenant_id', $tenant->id)->get();

    expect($appointments)->not->toBeEmpty();

    foreach ($appointments as $appointment) {
        expect($appointment->starts_at->isFuture())->toBeTrue()
            ->and($appointment->ends_at->greaterThan($appointment->starts_at))->toBeTrue();
    }
});

test('tenant:seed-demo fails loudly for an unknown tenant', function (): void {
    $exitCode = Artisan::call('tenant:seed-demo', ['tenant' => 'no-such-salon']);

    expect($exitCode)->toBe(1);
});

test('tenant:seed-demo fails loudly when no tenants exist', function (): void {
    $exitCode = Artisan::call('tenant:seed-demo');

    expect($exitCode)->toBe(1);
});
