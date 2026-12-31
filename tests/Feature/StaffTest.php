<?php

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

function staffPayload(array $overrides = []): array
{
    return array_merge([
        'title' => 'Jordan Blake',
        'color' => '#6366f1',
        'user_id' => null,
    ], $overrides);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->actingAs($this->owner);
});

test('the staff index lists only the current tenant staff', function (): void {
    Staff::factory()->for($this->tenant)->create(['title' => 'Home Member']);
    $foreignTenant = Tenant::factory()->create();
    Staff::factory()->for($foreignTenant)->create(['title' => 'Foreign Member']);

    $response = $this->get('/staff');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('staff', 1)
        ->where('staff.0.title', 'Home Member'));
});

test('an owner can create a staff member without a linked account', function (): void {
    $response = $this->post('/staff', staffPayload());

    $response->assertRedirect();

    $person = Staff::withoutTenantScope()->where('title', 'Jordan Blake')->firstOrFail();
    expect($person->tenant_id)->toBe($this->tenant->id)
        ->and($person->color)->toBe('#6366f1')
        ->and($person->user_id)->toBeNull();
});

test('a staff member may link a same-tenant user account', function (): void {
    $linked = User::factory()->for($this->tenant)->create(['email' => 'linked@salon.test']);

    $this->post('/staff', staffPayload(['user_id' => $linked->id]))->assertRedirect();

    $person = Staff::withoutTenantScope()->firstOrFail();
    expect($person->user_id)->toBe($linked->id);
});

test('staff validation rejects bad colors and missing titles', function (): void {
    $response = $this->post('/staff', staffPayload(['color' => 'purple', 'title' => '']));

    $response->assertSessionHasErrors(['color', 'title']);
});

test('a staff link cannot point at a user from another tenant', function (): void {
    $foreignTenant = Tenant::factory()->create();
    $foreignUser = User::factory()->for($foreignTenant)->create(['email' => 'foreign@other.test']);

    $this->post('/staff', staffPayload(['user_id' => $foreignUser->id]))
        ->assertSessionHasErrors(['user_id']);

    expect(Staff::withoutTenantScope()->count())->toBe(0);
});

test('the same user cannot be linked twice within a tenant', function (): void {
    $linked = User::factory()->for($this->tenant)->create();
    Staff::factory()->for($this->tenant)->create(['user_id' => $linked->id]);

    $this->post('/staff', staffPayload(['user_id' => $linked->id]))
        ->assertSessionHasErrors(['user_id']);

    expect(Staff::withoutTenantScope()->count())->toBe(1);
});

test('an owner can update a staff member', function (): void {
    $person = Staff::factory()->for($this->tenant)->create();

    $this->put("/staff/{$person->id}", staffPayload(['title' => 'New Name', 'color' => '#10b981']))
        ->assertRedirect(route('staff.index'));

    expect($person->fresh()?->title)->toBe('New Name')
        ->and($person->fresh()?->color)->toBe('#10b981');
});

test('updating a staff member can re-link the user account', function (): void {
    $person = Staff::factory()->for($this->tenant)->create();
    $linked = User::factory()->for($this->tenant)->create();

    $this->put("/staff/{$person->id}", staffPayload(['user_id' => $linked->id]))
        ->assertRedirect(route('staff.index'));

    expect($person->fresh()?->user_id)->toBe($linked->id);
});

test('an owner can delete an unused staff member', function (): void {
    $person = Staff::factory()->for($this->tenant)->create();

    $this->delete("/staff/{$person->id}")->assertRedirect(route('staff.index'));

    expect(Staff::withoutTenantScope()->count())->toBe(0);
});

test('a staff member with appointments cannot be deleted (friendly 422)', function (): void {
    $person = Staff::factory()->for($this->tenant)->create(['title' => 'Busy']);
    $service = Service::factory()->for($this->tenant)->create();
    $client = Client::factory()->for($this->tenant)->create();
    Appointment::factory()->for($this->tenant)->for($service)->for($person, 'staff')->for($client)->create();

    $this->delete("/staff/{$person->id}")->assertSessionHasErrors(['staff']);

    expect(Staff::withoutTenantScope()->where('id', $person->id)->exists())->toBeTrue();
});

afterEach(function (): void {
    TenantContext::forget();
});
