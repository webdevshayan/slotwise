<?php

use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRequiredException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    TenantContext::forget();
});

test('creating a tenant-owned row without tenant_id throws', function (): void {
    Service::query()->create(['name' => 'Haircut', 'duration_min' => 30, 'price' => 2500]);
})->throws(TenantRequiredException::class, 'without a tenant_id');

test('reads without tenant context throw for tenant-owned models', function (): void {
    TenantContext::forget();

    Service::query()->get();
})->throws(TenantRequiredException::class);

test('the global scope filters reads to the current tenant', function (): void {
    $tenantA = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon']);
    $tenantB = Tenant::query()->create(['name' => 'B Salon', 'slug' => 'b-salon']);

    $tenantA->services()->create(['name' => 'A Cut', 'duration_min' => 30, 'price' => 1000]);
    $tenantB->services()->create(['name' => 'B Cut', 'duration_min' => 30, 'price' => 1000]);

    TenantContext::set($tenantA->id);

    $names = Service::query()->pluck('name')->all();

    expect($names)->toBe(['A Cut']);
});

test('cross-tenant rows are invisible to findOrFail (404-not-403 policy)', function (): void {
    $tenantA = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon-2']);
    $tenantB = Tenant::query()->create(['name' => 'B Salon', 'slug' => 'b-salon-2']);
    $foreign = $tenantB->services()->create(['name' => 'B Cut', 'duration_min' => 30, 'price' => 1000]);

    TenantContext::set($tenantA->id);

    expect(Service::query()->find($foreign->id))->toBeNull();

    Service::query()->findOrFail($foreign->id);
})->throws(ModelNotFoundException::class);

test('cross-tenant rows cannot be mutated through scoped queries', function (): void {
    $tenantA = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon-3']);
    $tenantB = Tenant::query()->create(['name' => 'B Salon', 'slug' => 'b-salon-3']);
    $foreign = $tenantB->services()->create(['name' => 'Original', 'duration_min' => 30, 'price' => 1000]);

    TenantContext::set($tenantA->id);

    Service::query()->whereKey($foreign->id)->update(['name' => 'Hacked']);

    expect(DB::table('services')->where('id', $foreign->id)->value('name'))->toBe('Original');
});

test('User is resolvable without tenant context (global login identity)', function (): void {
    $tenant = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon-4']);
    $user = User::factory()->for($tenant)->create(['email' => 'login@example.com']);

    TenantContext::forget();

    $found = User::query()->where('email', 'login@example.com')->first();

    expect($found)->not->toBeNull()->and($found?->id)->toBe($user->id);
});

test('User queries are scoped once a context exists', function (): void {
    $tenantA = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon-5']);
    $tenantB = Tenant::query()->create(['name' => 'B Salon', 'slug' => 'b-salon-5']);

    User::factory()->for($tenantA)->create(['email' => 'a@example.com']);
    User::factory()->for($tenantB)->create(['email' => 'b@example.com']);

    TenantContext::set($tenantA->id);

    expect(User::query()->pluck('email')->all())->toBe(['a@example.com']);
});

test('the explicit withoutTenantScope escape hatch works for bootstrap lookups', function (): void {
    $tenant = Tenant::query()->create(['name' => 'A Salon', 'slug' => 'a-salon-6']);
    $user = User::factory()->for($tenant)->create(['email' => 'boot@example.com']);

    TenantContext::forget();

    $found = User::withoutTenantScope()->where('email', 'boot@example.com')->first();

    expect($found?->id)->toBe($user->id);
});
