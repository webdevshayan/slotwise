<?php

use App\Enums\TenantPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Config;
use Stripe\StripeClient;

/**
 * REAL Stripe test-mode integration (M9, contracts/billing.md). These tests
 * hit api.stripe.com with the STRIPE_SECRET_KEY test key and are therefore
 * GATED: they skip unless the key + price IDs are present. Locally the key
 * comes from the gitignored .env; CI maps the repo secrets (STRIPE_SECRET_KEY
 * / STRIPE_PRICE_STARTER / STRIPE_PRICE_PRO) into the test job so they run
 * there — and skip cleanly when they are absent. Everything else in the
 * billing suite uses container fakes / signed fixtures — see CheckoutTest
 * and WebhookTest.
 */
beforeEach(function (): void {
    // Tolerant read: Config::string() throws InvalidArgumentException on a
    // null value (Laravel 12) — unset env must yield '' so we can skip.
    $secret = (string) Config::get('cashier.secret', '');
    $starterPrice = (string) Config::get('slotwise.billing.plans.starter.price', '');
    $proPrice = (string) Config::get('slotwise.billing.plans.pro.price', '');

    if ($secret === '' || $starterPrice === '' || $proPrice === '') {
        $this->markTestSkipped(
            'Real Stripe integration gated: STRIPE_SECRET_KEY / STRIPE_PRICE_STARTER / '
            .'STRIPE_PRICE_PRO must be present (test-mode keys only).'
        );
    }

    if (! str_starts_with($secret, 'sk_test_') && ! str_starts_with($secret, 'rk_test_')) {
        $this->markTestSkipped('Real Stripe integration runs against TEST MODE keys only (sk_test_/rk_test_).');
    }
});

afterEach(function (): void {
    TenantContext::forget();
});

test('a real Stripe test-mode checkout session is created with the expected shape', function (): void {
    $tenant = Tenant::factory()->create(['plan' => TenantPlan::None]);
    TenantContext::set($tenant->id);
    $owner = User::factory()->for($tenant)->owner()->create();
    $this->actingAs($owner);

    $response = $this->post('/billing/checkout', ['plan' => 'starter']);

    expect($response->getStatusCode())->toBe(302);

    $location = $response->headers->get('Location');

    // Stripe Checkout session URL shape (host may be /c/pay/ or /g/pay/
    // depending on Stripe's rollout — the stable markers are the host and
    // the cs_test_ session id).
    expect($location)->toStartWith('https://checkout.stripe.com/')
        ->and($location)->toContain('cs_test_')
        // The tenant became a real Stripe test-mode customer (upserted by
        // Cashier during session creation). Note: customer ids do NOT carry
        // the _test_ marker (e.g. cus_VuWF… on restricted-key test accounts).
        ->and($tenant->refresh()->stripe_id)->toStartWith('cus_');
});

test('the configured Stripe price ids exist on the test account (readable, not checkout)', function (): void {
    $starterPrice = Config::string('slotwise.billing.plans.starter.price');
    $proPrice = Config::string('slotwise.billing.plans.pro.price');

    expect($starterPrice)->toStartWith('price_')
        ->and($proPrice)->toStartWith('price_');

    $client = new StripeClient(Config::string('cashier.secret'));

    $starter = $client->prices->retrieve($starterPrice);
    $pro = $client->prices->retrieve($proPrice);

    expect($starter->id)->toBe($starterPrice)
        ->and($starter->recurring?->interval)->toBe('month')
        ->and($starter->unit_amount)->toBe(1900) // Starter $19/mo (contracts/billing.md)
        ->and($pro->id)->toBe($proPrice)
        ->and($pro->recurring?->interval)->toBe('month')
        ->and($pro->unit_amount)->toBe(4900); // Pro $49/mo (contracts/billing.md)
});
