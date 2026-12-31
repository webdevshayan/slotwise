<?php

use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRequiredException;

afterEach(function (): void {
    TenantContext::forget();
});

test('the context holds exactly one tenant id per request', function (): void {
    expect(TenantContext::id())->toBeNull();

    TenantContext::set(7);
    expect(TenantContext::id())->toBe(7);

    TenantContext::set(9);
    expect(TenantContext::id())->toBe(9);
});

test('requiredId returns the current tenant id when set', function (): void {
    TenantContext::set(42);

    expect(TenantContext::requiredId())->toBe(42);
});

test('requiredId throws loudly when the context is empty', function (): void {
    TenantContext::forget();

    TenantContext::requiredId();
})->throws(TenantRequiredException::class);

test('forget clears the context', function (): void {
    TenantContext::set(3);
    TenantContext::forget();

    expect(TenantContext::id())->toBeNull();
});

test('requiredId throws when forgetting after set', function (): void {
    TenantContext::set(3);
    TenantContext::forget();

    TenantContext::requiredId();
})->throws(TenantRequiredException::class);
