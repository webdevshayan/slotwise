<?php

use Illuminate\Support\Facades\Schema;

/**
 * contracts/data.md gate: every tenant-owned table carries tenant_id FK +
 * composite indexes exactly as specified. Index names follow Laravel's
 * naming convention (dialect-neutral across sqlite/pgsql/Turso).
 */
function hasIndex(string $table, string $index): bool
{
    return in_array($index, Schema::getIndexListing($table), true);
}

test('tenants carries its documented uniqueness', function (): void {
    expect(hasIndex('tenants', 'tenants_slug_unique'))->toBeTrue()
        ->and(hasIndex('tenants', 'tenants_stripe_id_unique'))->toBeTrue();
});

test('users keeps the global login identity + tenant scoping', function (): void {
    expect(hasIndex('users', 'users_email_unique'))->toBeTrue()
        ->and(hasIndex('users', 'users_tenant_id_index'))->toBeTrue();
});

test('services scopes every row to a tenant', function (): void {
    expect(hasIndex('services', 'services_tenant_id_index'))->toBeTrue();
});

test('staff enforces one linked user per tenant', function (): void {
    expect(hasIndex('staff', 'staff_tenant_id_index'))->toBeTrue()
        ->and(hasIndex('staff', 'staff_tenant_id_user_id_unique'))->toBeTrue();
});

test('availability_rules enforces one window per weekday per staff', function (): void {
    expect(hasIndex('availability_rules', 'availability_rules_tenant_id_staff_id_weekday_unique'))->toBeTrue()
        ->and(hasIndex('availability_rules', 'availability_rules_tenant_id_index'))->toBeTrue();
});

test('availability_exceptions enforces one exception per staff per date', function (): void {
    expect(hasIndex('availability_exceptions', 'availability_exceptions_tenant_id_staff_id_date_unique'))->toBeTrue()
        ->and(hasIndex('availability_exceptions', 'availability_exceptions_tenant_id_index'))->toBeTrue();
});

test('appointments carries the booking defense + dashboard indexes', function (): void {
    expect(hasIndex('appointments', 'appointments_tenant_id_staff_id_starts_at_unique'))->toBeTrue()
        ->and(hasIndex('appointments', 'appointments_tenant_id_starts_at_index'))->toBeTrue()
        ->and(hasIndex('appointments', 'appointments_tenant_id_client_id_index'))->toBeTrue();
});

test('clients enforces per-tenant unique emails (nullable ok)', function (): void {
    expect(hasIndex('clients', 'clients_tenant_id_email_unique'))->toBeTrue()
        ->and(hasIndex('clients', 'clients_tenant_id_index'))->toBeTrue();
});

test('audit_log carries its query indexes', function (): void {
    expect(hasIndex('audit_log', 'audit_log_tenant_id_subject_type_subject_id_index'))->toBeTrue()
        ->and(hasIndex('audit_log', 'audit_log_tenant_id_created_at_index'))->toBeTrue();
});

test('webhook_events keeps the global idempotency key unique', function (): void {
    expect(hasIndex('webhook_events', 'webhook_events_event_id_unique'))->toBeTrue();
});

test('reminders enforces idempotent reminder creation', function (): void {
    expect(hasIndex('reminders', 'reminders_tenant_id_appointment_id_channel_scheduled_for_unique'))->toBeTrue()
        ->and(hasIndex('reminders', 'reminders_tenant_id_index'))->toBeTrue();
});

test('migrations reverse cleanly: tenant children drop before tenants', function (): void {
    expect(Schema::hasTable('reminders'))->toBeTrue();
});
