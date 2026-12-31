<?php

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;

/**
 * M7 (contracts/booking.md): the owner audit viewer renders own-tenant
 * entries only; staff hits ROLE_FORBIDDEN; entries carry actor + diff.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->staffUser = User::factory()->for($this->tenant)->create();
});

test('the owner sees the audit viewer with own-tenant entries', function (): void {
    $own = AuditLog::query()->create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'action' => 'appointment.cancelled',
        'subject_type' => 'appointment',
        'subject_id' => 42,
        'diff_json' => ['before' => ['status' => 'booked'], 'after' => ['status' => 'cancelled'], '_actor' => 'owner'],
    ]);

    $foreign = Tenant::factory()->create();
    AuditLog::query()->create([
        'tenant_id' => $foreign->id,
        'user_id' => null,
        'action' => 'appointment.completed',
        'subject_type' => 'appointment',
        'subject_id' => 7,
        'diff_json' => ['before' => ['status' => 'booked'], 'after' => ['status' => 'done'], '_actor' => 'client'],
    ]);

    $this->actingAs($this->owner)->get('/audit-log')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard/AuditLog')
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $own->id)
            ->where('entries.data.0.action', 'appointment.cancelled')
            ->where('entries.data.0.actor', $this->owner->name));
});

test('staff cannot open the audit viewer (ROLE_FORBIDDEN)', function (): void {
    $this->actingAs($this->staffUser)->getJson('/audit-log')
        ->assertStatus(403)
        ->assertJsonPath('code', 'ROLE_FORBIDDEN');
});
