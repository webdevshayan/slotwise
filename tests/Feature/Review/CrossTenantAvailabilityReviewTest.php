<?php

use App\Models\AvailabilityException;
use App\Models\AvailabilityRule;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * REVIEW ARTIFACT (refs #6) — extends the contracts/tenancy.md cross-tenant
 * matrix to the availability entities the builder's suites leave uncovered.
 * The builder's CoverageRuleTest-style checks already 404 foreign STAFF ids on
 * the availability routes; the untested surface is the SECOND route binding:
 * AvailabilityExceptionController::destroy() binds {exception} separately from
 * {staff}, so a foreign exception id passed under the actor's OWN staff id is
 * a distinct attack path. Per the 404-not-403 policy, every foreign/unknown id
 * must yield an indistinguishable 404 and leave the foreign row untouched.
 */
beforeEach(function (): void {
    $this->tenantA = Tenant::factory()->create(['slug' => 'salon-a']);
    $this->tenantB = Tenant::factory()->create(['slug' => 'salon-b']);

    $this->actor = User::factory()->for($this->tenantA)->owner()->create();
    $this->actingAs($this->actor);

    $this->ownStaff = Staff::factory()->for($this->tenantA)->create(['title' => 'A Person']);
    $this->foreignStaff = Staff::factory()->for($this->tenantB)->create(['title' => 'B Person']);

    $this->foreignRule = AvailabilityRule::factory()->for($this->tenantB)->for($this->foreignStaff)->create([
        'weekday' => 1,
        'start_time' => '09:00',
        'end_time' => '17:00',
    ]);

    $this->foreignException = AvailabilityException::factory()->for($this->tenantB)->for($this->foreignStaff)->create([
        'date' => '2026-07-04',
        'is_off' => true,
    ]);
});

afterEach(function (): void {
    TenantContext::forget();
});

test('DELETE of a foreign exception via the foreign staff route is 404 and the row survives', function (): void {
    $this->delete("/staff/{$this->foreignStaff->id}/exceptions/{$this->foreignException->id}")
        ->assertNotFound();

    expect(DB::table('availability_exceptions')->find($this->foreignException->id))->not->toBeNull();
});

test('a foreign exception id smuggled under the OWN staff id is still 404 (second binding is scoped)', function (): void {
    $this->delete("/staff/{$this->ownStaff->id}/exceptions/{$this->foreignException->id}")
        ->assertNotFound();

    expect(DB::table('availability_exceptions')->find($this->foreignException->id))->not->toBeNull();
});

test('unknown exception ids are indistinguishable from foreign ones (both plain 404)', function (): void {
    $unknown = "/staff/{$this->ownStaff->id}/exceptions/99999";

    $this->delete($unknown)->assertNotFound();

    $json = $this->deleteJson($unknown);

    expect($json)->toBeNotFoundEnvelope();
});

test('a foreign staff availability template is untouched by a 404 PUT attempt', function (): void {
    $this->put("/staff/{$this->foreignStaff->id}/availability", [
        'rules' => [
            ['weekday' => 1, 'start_time' => '01:00', 'end_time' => '02:00'],
        ],
    ])->assertNotFound();

    $rows = DB::table('availability_rules')->where('staff_id', $this->foreignStaff->id)->get();

    // TIME columns round-trip differently per driver: sqlite echoes the stored
    // literal ('09:00'), Postgres zero-pads it ('09:00:00'). Normalize both to
    // HH:MM so the assertion targets the VALUE — the original template, never
    // the attempted 01:00/02:00 payload — rather than driver byte formatting.
    $toHHMM = static fn (string $raw): string => Carbon::parse($raw)->format('H:i');

    expect($rows)->toHaveCount(1)
        ->and($toHHMM($rows[0]->start_time))->toBe('09:00')
        ->and($toHHMM($rows[0]->end_time))->toBe('17:00');
});

test('cross-tenant writes never leak into the foreign tenant: no rule or exception rows are created', function (): void {
    $this->put("/staff/{$this->foreignStaff->id}/availability", ['rules' => []])->assertNotFound();
    $this->post("/staff/{$this->foreignStaff->id}/exceptions", ['date' => '2026-07-04', 'is_off' => true])->assertNotFound();
    $this->delete("/staff/{$this->foreignStaff->id}/exceptions/{$this->foreignException->id}")->assertNotFound();

    expect(DB::table('availability_rules')->where('tenant_id', $this->tenantB->id)->count())->toBe(1)
        ->and(DB::table('availability_exceptions')->where('tenant_id', $this->tenantB->id)->count())->toBe(1);
});
