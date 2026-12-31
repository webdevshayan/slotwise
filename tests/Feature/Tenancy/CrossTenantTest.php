<?php

use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Cross-tenant matrix subset (contracts/tenancy.md rows 2–7): service and
 * staff read/update/delete must be indistinguishable from missing resources
 * — 404, never 403, and the foreign rows must stay untouched.
 */
beforeEach(function (): void {
    $this->tenantA = Tenant::factory()->create(['slug' => 'salon-a']);
    $this->tenantB = Tenant::factory()->create(['slug' => 'salon-b']);

    $this->actor = User::factory()->for($this->tenantA)->owner()->create();
    $this->actingAs($this->actor);

    $this->foreignService = Service::factory()->for($this->tenantB)->create(['name' => 'B Cut']);
    $this->foreignStaff = Staff::factory()->for($this->tenantB)->create(['title' => 'B Person']);
});

afterEach(function (): void {
    TenantContext::forget();
});

test('cross-tenant service read is 404', function (): void {
    $this->get("/services/{$this->foreignService->id}")->assertNotFound();
});

test('cross-tenant service update is 404 and leaves the row unchanged', function (): void {
    $this->put("/services/{$this->foreignService->id}", [
        'name' => 'Hacked',
        'duration_min' => 30,
        'price' => 1,
    ])->assertNotFound();

    $row = DB::table('services')->find($this->foreignService->id);
    expect($row->name)->toBe('B Cut')
        ->and($row->price)->toBe($this->foreignService->price);
});

test('cross-tenant service delete is 404 and leaves the row intact', function (): void {
    $this->delete("/services/{$this->foreignService->id}")->assertNotFound();

    expect(DB::table('services')->find($this->foreignService->id))->not->toBeNull();
});

test('cross-tenant staff read is 404', function (): void {
    $this->get("/staff/{$this->foreignStaff->id}")->assertNotFound();
});

test('cross-tenant staff update is 404 and leaves the row unchanged', function (): void {
    $this->put("/staff/{$this->foreignStaff->id}", [
        'title' => 'Hacked',
        'color' => '#000000',
    ])->assertNotFound();

    $row = DB::table('staff')->find($this->foreignStaff->id);
    expect($row->title)->toBe('B Person')
        ->and($row->color)->toBe($this->foreignStaff->color);
});

test('cross-tenant staff delete is 404 and leaves the row intact', function (): void {
    $this->delete("/staff/{$this->foreignStaff->id}")->assertNotFound();

    expect(DB::table('staff')->find($this->foreignStaff->id))->not->toBeNull();
});

test('unknown ids behave exactly like foreign ids (indistinguishable 404)', function (): void {
    $this->get('/services/99999')->assertNotFound();
    $this->get('/staff/99999')->assertNotFound();
});

test('client rows of another tenant are invisible via scoped queries', function (): void {
    $foreignClient = Client::factory()->for($this->tenantB)->create(['name' => 'Foreign Client']);

    TenantContext::set($this->tenantA->id);

    expect(DB::table('clients')->where('tenant_id', $this->tenantA->id)->count())->toBe(0)
        ->and(Client::query()->whereKey($foreignClient->id)->exists())->toBeFalse();
});
