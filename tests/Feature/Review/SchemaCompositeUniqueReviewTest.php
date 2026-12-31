<?php

use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REVIEW ARTIFACT (refs #6) — independent verification of the schema gate in
 * contracts/data.md. The builder's SchemaTest locks index NAMES; this suite
 * goes further and locks:
 *
 *  1. the exact index inventory for appointments / clients / services / staff
 *     (nothing missing, nothing extra),
 *  2. the composite-unique column ORDER (tenant_id must be the leading column
 *     — every uniqueness constraint includes tenant_id), asserted against the
 *     live DB index listing,
 *  3. BEHAVIOR: a raw duplicate insert bypassing Eloquent must hit the
 *     appointments UNIQUE(tenant_id, staff_id, starts_at) constraint — this
 *     pre-validates M5's booking defense layer 3 ("slot taken") against the
 *     actual engine, not just a name check.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->service = Service::factory()->for($this->tenant)->create();
    $this->staff = Staff::factory()->for($this->tenant)->create();
    $this->client = Client::factory()->for($this->tenant)->create();

    $this->slot = Carbon::parse('2027-03-01 10:00:00');
});

/**
 * sqlite's PRAGMA-based listing includes the implicit `primary` index; filter
 * it so the inventory assertions speak only about declared indexes.
 */
function declaredIndexes(string $table): array
{
    return array_values(array_filter(
        Schema::getIndexListing($table),
        static fn (string $index): bool => $index !== 'primary',
    ));
}

function bookingRow(int $tenantId, int $staffId, int $serviceId, int $clientId, string $startsAt): array
{
    return [
        'tenant_id' => $tenantId,
        'staff_id' => $staffId,
        'service_id' => $serviceId,
        'client_id' => $clientId,
        'starts_at' => $startsAt,
        'ends_at' => Carbon::parse($startsAt)->addMinutes(30)->format('Y-m-d H:i:s'),
        'status' => 'booked',
        'source' => 'public',
        'created_at' => now(),
        'updated_at' => now(),
    ];
}

test('appointments index inventory is exactly the contracted set', function (): void {
    $indexes = declaredIndexes('appointments');

    expect($indexes)->toContain('appointments_tenant_id_staff_id_starts_at_unique')
        ->and($indexes)->toContain('appointments_tenant_id_starts_at_index')
        ->and($indexes)->toContain('appointments_tenant_id_client_id_index')
        ->and($indexes)->toContain('appointments_tenant_id_index')
        // nothing beyond the contracted set
        ->and(count($indexes))->toBe(4);
});

test('services keeps tenant scoping and no spurious name uniqueness', function (): void {
    // Contract: names may repeat within a tenant — no unique index on name.
    $indexes = declaredIndexes('services');

    expect($indexes)->toContain('services_tenant_id_index')
        ->and(count($indexes))->toBe(1)
        ->and(collect($indexes)->filter(fn (string $i): bool => str_contains($i, 'unique')))->toBeEmpty();
});

test('staff composite unique covers (tenant_id, user_id)', function (): void {
    $indexes = declaredIndexes('staff');

    expect($indexes)->toContain('staff_tenant_id_user_id_unique')
        ->and($indexes)->toContain('staff_tenant_id_index')
        ->and(count($indexes))->toBe(2);
});

test('clients composite unique covers (tenant_id, email) only', function (): void {
    $indexes = declaredIndexes('clients');

    expect($indexes)->toContain('clients_tenant_id_email_unique')
        ->and($indexes)->toContain('clients_tenant_id_index')
        ->and(count($indexes))->toBe(2);
});

test('every composite unique on the audited tables leads with tenant_id', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Column-order introspection via PRAGMA is sqlite-specific; the name-based inventory tests above stay cross-dialect.');
    }

    $checks = [
        'appointments_tenant_id_staff_id_starts_at_unique' => ['tenant_id', 'staff_id', 'starts_at'],
        'clients_tenant_id_email_unique' => ['tenant_id', 'email'],
        'staff_tenant_id_user_id_unique' => ['tenant_id', 'user_id'],
    ];

    foreach ($checks as $index => $expectedColumns) {
        $columns = collect(DB::select("PRAGMA index_info('{$index}')"))
            ->sortBy('seqno')
            ->pluck('name')
            ->values()
            ->all();

        expect($columns)->toBe($expectedColumns, "Index {$index} must lead with tenant_id");
    }
});

test('a raw duplicate (tenant_id, staff_id, starts_at) insert hits the DB constraint', function (): void {
    $row = bookingRow($this->tenant->id, $this->staff->id, $this->service->id, $this->client->id, $this->slot->format('Y-m-d H:i:s'));

    DB::table('appointments')->insert($row);

    // Same staff, same instant, different client/status — Eloquent-free insert
    // so no app-layer guard can mask the constraint. This is M5 defense layer 3.
    $duplicate = $row;
    $duplicate['client_id'] = $this->client->id;
    $duplicate['status'] = 'cancelled';

    DB::table('appointments')->insert($duplicate);
})->throws(UniqueConstraintViolationException::class);

test('the unique constraint is not broader than contracted: different staff at the same instant books fine', function (): void {
    $otherStaff = Staff::factory()->for($this->tenant)->create();

    DB::table('appointments')->insert(bookingRow($this->tenant->id, $this->staff->id, $this->service->id, $this->client->id, $this->slot->format('Y-m-d H:i:s')));

    DB::table('appointments')->insert(bookingRow($this->tenant->id, $otherStaff->id, $this->service->id, $this->client->id, $this->slot->format('Y-m-d H:i:s')));

    expect(DB::table('appointments')->count())->toBe(2);
});

test('the unique constraint is tenant-agnostic by design: two tenants may hold the same slot', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherStaff = Staff::factory()->for($otherTenant)->create();
    $otherService = Service::factory()->for($otherTenant)->create();
    $otherClient = Client::factory()->for($otherTenant)->create();

    DB::table('appointments')->insert(bookingRow($this->tenant->id, $this->staff->id, $this->service->id, $this->client->id, $this->slot->format('Y-m-d H:i:s')));

    DB::table('appointments')->insert(bookingRow($otherTenant->id, $otherStaff->id, $otherService->id, $otherClient->id, $this->slot->format('Y-m-d H:i:s')));

    expect(DB::table('appointments')->count())->toBe(2);
});

test('clients allows multiple NULL emails within one tenant (contracted)', function (): void {
    Client::factory()->for($this->tenant)->create(['email' => null]);
    Client::factory()->for($this->tenant)->create(['email' => null]);

    expect(DB::table('clients')->where('tenant_id', $this->tenant->id)->whereNull('email')->count())->toBe(2);
});
