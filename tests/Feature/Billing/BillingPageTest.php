<?php

use App\Enums\TenantPlan;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * GET /billing (contracts/api.md billing routes): Inertia page showing plan,
 * trial, subscription summary, payment-failure flag, and invoices. View-only
 * for every plan state ("Billing portal + invoices | view only | on | on").
 */
afterEach(function (): void {
    TenantContext::forget();
});

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    TenantContext::set($this->tenant->id);
    $this->owner = User::factory()->for($this->tenant)->owner()->create();
    $this->actingAs($this->owner);
});

test('the billing page renders for an owner on the trial (starter level)', function (): void {
    $response = $this->get('/billing');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Billing/Index')
        ->where('plan', TenantPlan::Starter->value)
        ->where('trial.onTrial', true)
        ->where('subscription', null)
        ->where('paymentFailedAt', null)
        ->where('invoices', []));
});

test('the billing page reflects the tenant plan and payment-failure flag', function (): void {
    $this->tenant->forceFill(['plan' => TenantPlan::Pro, 'payment_failed_at' => now()])->save();

    $response = $this->get('/billing');

    $response->assertInertia(fn ($page) => $page
        ->where('plan', TenantPlan::Pro->value)
        ->where('paymentFailedAt', fn ($value) => is_string($value) && $value !== ''));
});

test('an expired trial tenant can still view the billing page (view-only cell)', function (): void {
    $this->tenant->forceFill([
        'plan' => TenantPlan::None,
        'trial_ends_at' => now()->subDay(),
    ])->save();

    $response = $this->get('/billing');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->where('plan', TenantPlan::None->value)
        ->where('trial.onTrial', false));
});

test('staff role cannot open the billing page (403 ROLE_FORBIDDEN)', function (): void {
    $staff = User::factory()->for($this->tenant)->create(['role' => UserRole::Staff]);
    $this->actingAs($staff);

    $this->getJson('/billing')->assertStatus(403);
    $this->get('/billing')->assertStatus(403);
});

test('guests are redirected to login from the billing page', function (): void {
    auth()->guard('web')->logout();

    $this->get('/billing')->assertRedirect(route('login'));
});
