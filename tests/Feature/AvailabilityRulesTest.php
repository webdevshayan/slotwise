<?php

use App\Models\AvailabilityException;
use App\Models\AvailabilityRule;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->staff = Staff::factory()->for($this->tenant)->create();
    $this->actingAs($this->owner);
});

afterEach(function (): void {
    TenantContext::forget();
});

function weeklyPayload(array $rules): array
{
    return ['rules' => $rules];
}

test('the availability page shows the weekly rules', function (): void {
    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create(['weekday' => 1]);

    $response = $this->get("/staff/{$this->staff->id}/availability");

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->has('rules', 1)->where('rules.0.weekday', 1));
});

test('PUT replaces the whole weekly template', function (): void {
    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create(['weekday' => 0]);

    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '17:00'],
        ['weekday' => 3, 'start_time' => '10:00', 'end_time' => '18:30'],
    ]))->assertRedirect(route('staff.availability.show', ['staff' => $this->staff->id]));

    $rows = DB::table('availability_rules')->where('staff_id', $this->staff->id)->orderBy('weekday')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->start_time)->toBe('09:00:00')
        ->and($rows[1]->end_time)->toBe('18:30:00');
});

test('a second window for the same weekday is rejected with 422', function (): void {
    AvailabilityRule::factory()->for($this->tenant)->for($this->staff)->create(['weekday' => 1]);

    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00'],
        ['weekday' => 1, 'start_time' => '13:00', 'end_time' => '17:00'],
    ]))->assertSessionHasErrors(['rules']);

    expect(DB::table('availability_rules')->where('staff_id', $this->staff->id)->count())->toBe(1);
});

test('windows where end is not after start are rejected', function (): void {
    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 2, 'start_time' => '17:00', 'end_time' => '09:00'],
    ]))->assertSessionHasErrors(['rules']);

    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 2, 'start_time' => '10:00', 'end_time' => '10:00'],
    ]))->assertSessionHasErrors(['rules']);
});

test('an overnight window is rejected by validation', function (): void {
    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 2, 'start_time' => '22:00', 'end_time' => '06:00'],
    ]))->assertSessionHasErrors(['rules']);

    expect(DB::table('availability_rules')->where('staff_id', $this->staff->id)->count())->toBe(0);
});

test('weekday outside 0-6 is rejected', function (): void {
    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 7, 'start_time' => '09:00', 'end_time' => '17:00'],
    ]))->assertSessionHasErrors(['rules.*.weekday']);
});

test('rules stay tenant-scoped between staff members', function (): void {
    $other = Staff::factory()->for($this->tenant)->create();

    $this->put("/staff/{$this->staff->id}/availability", weeklyPayload([
        ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '17:00'],
    ]))->assertRedirect();

    expect(DB::table('availability_rules')->where('staff_id', $other->id)->count())->toBe(0)
        ->and(DB::table('availability_rules')->where('staff_id', $this->staff->id)->count())->toBe(1);
});

test('POST creates a day-off exception', function (): void {
    $this->post("/staff/{$this->staff->id}/exceptions", [
        'date' => '2026-07-04',
        'is_off' => true,
    ])->assertRedirect(route('staff.availability.show', ['staff' => $this->staff->id]));

    $exception = AvailabilityException::withoutTenantScope()->firstOrFail();
    expect($exception->is_off)->toBeTrue()
        ->and($exception->custom_window)->toBeNull();
});

test('POST creates a custom-window exception replacing the template', function (): void {
    $this->post("/staff/{$this->staff->id}/exceptions", [
        'date' => '2026-07-04',
        'custom_window' => [
            ['start' => '10:00', 'end' => '12:30'],
            ['start' => '13:30', 'end' => '16:00'],
        ],
    ])->assertRedirect();

    $exception = AvailabilityException::withoutTenantScope()->firstOrFail();
    expect($exception->custom_window)->toBe([
        ['start' => '10:00:00', 'end' => '12:30:00'],
        ['start' => '13:30:00', 'end' => '16:00:00'],
    ]);
});

test('a second exception for the same staff + date is rejected (unique gate)', function (): void {
    AvailabilityException::factory()->for($this->tenant)->for($this->staff)->create([
        'date' => '2026-07-04',
        'is_off' => true,
    ]);

    $this->post("/staff/{$this->staff->id}/exceptions", [
        'date' => '2026-07-04',
        'is_off' => false,
        'custom_window' => [['start' => '09:00', 'end' => '12:00']],
    ])->assertSessionHasErrors(['date']);
});

test('an exception with neither day-off nor window is rejected', function (): void {
    $this->post("/staff/{$this->staff->id}/exceptions", [
        'date' => '2026-07-04',
        'is_off' => false,
    ])->assertSessionHasErrors(['date']);
});

test('inverted custom windows are rejected', function (): void {
    $this->post("/staff/{$this->staff->id}/exceptions", [
        'date' => '2026-07-04',
        'custom_window' => [['start' => '15:00', 'end' => '09:00']],
    ])->assertSessionHasErrors(['date']);
});

test('DELETE removes the exception', function (): void {
    $exception = AvailabilityException::factory()->for($this->tenant)->for($this->staff)->create([
        'date' => '2026-07-04',
    ]);

    $this->delete("/staff/{$this->staff->id}/exceptions/{$exception->id}")
        ->assertRedirect(route('staff.availability.show', ['staff' => $this->staff->id]));

    expect(AvailabilityException::withoutTenantScope()->count())->toBe(0);
});

test('cross-tenant availability routes are 404 (never 403)', function (): void {
    $foreignTenant = Tenant::factory()->create();
    $foreignStaff = Staff::factory()->for($foreignTenant)->create();

    $this->get("/staff/{$foreignStaff->id}/availability")->assertNotFound();
    $this->put("/staff/{$foreignStaff->id}/availability", weeklyPayload([]))->assertNotFound();
    $this->post("/staff/{$foreignStaff->id}/exceptions", ['date' => '2026-07-04', 'is_off' => true])->assertNotFound();
});

test('staff-role users cannot edit availability (owner only)', function (): void {
    $staffUser = User::factory()->for($this->tenant)->create();

    $this->actingAs($staffUser)
        ->put("/staff/{$this->staff->id}/availability", weeklyPayload([]))
        ->assertStatus(403);
});
