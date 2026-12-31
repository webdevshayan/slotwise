<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

function servicePayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Precision Cut',
        'duration_min' => 45,
        'price' => 4200,
        'buffer_min' => 10,
    ], $overrides);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->actingAs($this->owner);
});

test('the services index lists only the current tenant services', function (): void {
    Service::factory()->for($this->tenant)->create(['name' => 'A Cut']);
    $foreignTenant = Tenant::factory()->create();
    Service::factory()->for($foreignTenant)->create(['name' => 'Foreign Cut']);

    $response = $this->get('/services');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('services', 1)
        ->where('services.0.name', 'A Cut'));
});

test('an owner can create a service', function (): void {
    $response = $this->post('/services', servicePayload());

    $response->assertRedirect(route('services.index'));

    $service = Service::withoutTenantScope()->where('name', 'Precision Cut')->firstOrFail();
    expect($service->tenant_id)->toBe($this->tenant->id)
        ->and($service->duration_min)->toBe(45)
        ->and($service->price)->toBe(4200)
        ->and($service->buffer_min)->toBe(10);
});

test('service validation rejects out-of-range fields', function (): void {
    $response = $this->post('/services', servicePayload([
        'duration_min' => 4,
        'price' => -1,
        'buffer_min' => 121,
    ]));

    $response->assertSessionHasErrors(['duration_min', 'price', 'buffer_min']);
    expect(Service::withoutTenantScope()->count())->toBe(0);
});

test('service duration upper bound is 480 minutes', function (): void {
    $this->post('/services', servicePayload(['duration_min' => 480]))
        ->assertRedirect(route('services.index'));

    $this->post('/services', servicePayload(['name' => 'Too Long', 'duration_min' => 481]))
        ->assertSessionHasErrors(['duration_min']);
});

test('two tenants may hold identical service names (no cross-tenant uniqueness)', function (): void {
    $foreignTenant = Tenant::factory()->create();
    Service::factory()->for($foreignTenant)->create(['name' => 'Precision Cut']);

    $this->post('/services', servicePayload())->assertRedirect(route('services.index'));

    expect(Service::withoutTenantScope()->where('name', 'Precision Cut')->count())->toBe(2);
});

test('an owner can update a service', function (): void {
    $service = Service::factory()->for($this->tenant)->create();

    $this->put("/services/{$service->id}", servicePayload(['name' => 'Renamed']))
        ->assertRedirect(route('services.index'));

    expect($service->fresh()?->name)->toBe('Renamed')
        ->and($service->fresh()?->duration_min)->toBe(45);
});

test('an owner can delete an unused service', function (): void {
    $service = Service::factory()->for($this->tenant)->create();

    $this->delete("/services/{$service->id}")->assertRedirect(route('services.index'));

    expect(Service::withoutTenantScope()->count())->toBe(0);
});

test('a service with appointments cannot be deleted (friendly 422)', function (): void {
    $service = Service::factory()->for($this->tenant)->create(['name' => 'Booked']);
    $person = Staff::factory()->for($this->tenant)->create();
    $client = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($service)->for($person, 'staff')->for($client)->create();

    $this->delete("/services/{$service->id}")->assertSessionHasErrors(['service']);

    expect(Service::withoutTenantScope()->where('id', $service->id)->exists())->toBeTrue();
});

test('staff-role users get 403 on owner-only service routes', function (): void {
    $staffUser = User::factory()->for($this->tenant)->create(['role' => UserRole::Staff]);
    $service = Service::factory()->for($this->tenant)->create();

    $this->actingAs($staffUser);

    $this->get('/services')->assertStatus(403);
    $this->post('/services', servicePayload())->assertStatus(403);
    $this->put("/services/{$service->id}", servicePayload())->assertStatus(403);
    $this->delete("/services/{$service->id}")->assertStatus(403);
});

test('the 403 carries the ROLE_FORBIDDEN envelope code for JSON requests', function (): void {
    $staffUser = User::factory()->for($this->tenant)->create(['role' => UserRole::Staff]);

    $response = $this->actingAs($staffUser)->getJson('/services');

    expect($response->status())->toBe(403)
        ->and($response->json('code'))->toBe('ROLE_FORBIDDEN');
});

afterEach(function (): void {
    TenantContext::forget();
});
