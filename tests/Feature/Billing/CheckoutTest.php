<?php

use App\Enums\TenantPlan;
use App\Enums\UserRole;
use App\Models\Subscription as CashierSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Customer;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\CustomerService;
use Stripe\StripeClient;
use Tests\Support\FakeStripeClient;

/**
 * M9 gate (contracts/billing.md checkout flow): the checkout session is
 * created with the correct price + tenant customer + remaining trial, staff
 * role is 403, invalid plans 422, and the app never trusts the redirect back
 * (no plan writes outside webhooks). Stripe is faked at the SDK-client level
 * via the container (Cashier::stripe() resolves StripeClient from it).
 */
afterEach(function (): void {
    TenantContext::forget();
    Mockery::close();
});

function billingTenantOwner(): array
{
    $tenant = Tenant::factory()->create(['plan' => TenantPlan::None]);
    TenantContext::set($tenant->id);
    $owner = User::factory()->for($tenant)->owner()->create();
    test()->actingAs($owner);

    return [$tenant, $owner];
}

/**
 * Capture holder for the Stripe payloads faked at the SDK-client level
 * (object semantics: list-assignment would break array references).
 */
final class StripeCaptures
{
    /** @var array<string, mixed>|null */
    public ?array $sessionParams = null;

    /** @var array<string, mixed>|null */
    public ?array $customerParams = null;
}

/**
 * Binds a fake StripeClient (Tests\Support\FakeStripeClient) capturing the
 * checkout session + customer creation payloads. Cashier::stripe() resolves
 * StripeClient from the container, so the bind intercepts every Cashier API
 * call.
 */
function fakeStripeClient(): StripeCaptures
{
    $captures = new StripeCaptures;

    $sessions = Mockery::mock(SessionService::class);
    $sessions->shouldReceive('create')->once()->andReturnUsing(
        function (array $params) use ($captures): Session {
            $captures->sessionParams = $params;

            return Session::constructFrom([
                'id' => 'cs_mocked',
                'url' => 'https://checkout.stripe.com/c/pay/cs_mocked',
            ]);
        },
    );

    $customers = Mockery::mock(CustomerService::class);
    $customers->shouldReceive('create')->andReturnUsing(
        function (array $params) use ($captures): Customer {
            $captures->customerParams = $params;

            return Customer::constructFrom(['id' => 'cus_mocked_'.Str::lower(Str::random(10))]);
        },
    );

    app()->bind(StripeClient::class, fn (): StripeClient => new FakeStripeClient($sessions, $customers));

    return $captures;
}

beforeEach(function (): void {
    config()->set('slotwise.billing.plans.starter.price', 'price_starter_fixture');
    config()->set('slotwise.billing.plans.pro.price', 'price_pro_fixture');
});

test('an owner checkout creates a subscription-mode session for the tenant customer with the trial honored', function (): void {
    [$tenant, $owner] = billingTenantOwner();
    $captures = fakeStripeClient();

    $response = $this->post('/billing/checkout', ['plan' => 'starter']);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('https://checkout.stripe.com/c/pay/cs_mocked');

    $sessionParams = $captures->sessionParams;
    expect($sessionParams['mode'])->toBe('subscription')
        ->and($sessionParams['line_items'])->toBe([['price' => 'price_starter_fixture', 'quantity' => 1]])
        ->and($sessionParams['metadata']['tenant_id'])->toBe((string) $tenant->id)
        ->and($sessionParams['success_url'])->toContain(route('billing'))
        ->and($sessionParams['cancel_url'])->toContain(route('billing'))
        ->and($sessionParams['subscription_data']['trial_end'])->toBe($tenant->trial_ends_at->getTimestamp());

    expect($captures->customerParams['email'])->toBe($owner->email)
        ->and($tenant->refresh()->stripe_id)->toStartWith('cus_');
});

test('an owner without a remaining trial checks out with no trial_end', function (): void {
    $tenant = Tenant::factory()->create(['plan' => TenantPlan::None, 'trial_ends_at' => now()->subDay()]);
    TenantContext::set($tenant->id);
    $owner = User::factory()->for($tenant)->owner()->create();
    test()->actingAs($owner);

    $captures = fakeStripeClient();

    $this->post('/billing/checkout', ['plan' => 'pro']);

    $sessionParams = $captures->sessionParams;
    expect($sessionParams['mode'])->toBe('subscription')
        ->and($sessionParams['line_items'])->toBe([['price' => 'price_pro_fixture', 'quantity' => 1]])
        ->and($sessionParams['subscription_data']['trial_end'] ?? null)->toBeNull();
});

test('checkout never flips tenants.plan — only webhooks do', function (): void {
    [$tenant, $ignored] = billingTenantOwner();
    fakeStripeClient();

    $this->post('/billing/checkout', ['plan' => 'starter']);

    expect($tenant->refresh()->plan)->toBe(TenantPlan::None)
        ->and(CashierSubscription::query()->count())->toBe(0);
});

test('staff role hits owner-only billing checkout with 403 ROLE_FORBIDDEN', function (): void {
    [$tenant, $ignored] = billingTenantOwner();
    $staff = User::factory()->for($tenant)->create(['role' => UserRole::Staff]);
    test()->actingAs($staff);
    TenantContext::set($tenant->id);

    $response = $this->getJson('/billing');

    expect($response->getStatusCode())->toBe(403)
        ->and($response->json('code'))->toBe('ROLE_FORBIDDEN');

    $this->postJson('/billing/checkout', ['plan' => 'starter'])
        ->assertStatus(403);
});

test('invalid plan values fail validation with 422', function (): void {
    [$tenant, $ignored] = billingTenantOwner();

    $this->postJson('/billing/checkout', ['plan' => 'enterprise-ultra'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['plan']);

    $this->postJson('/billing/checkout', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['plan']);
});

test('a plan without a configured price is not purchasable (422 VALIDATION)', function (): void {
    [$tenant, $ignored] = billingTenantOwner();
    config()->set('slotwise.billing.plans.starter.price', null);

    $response = $this->postJson('/billing/checkout', ['plan' => 'starter']);

    expect($response->getStatusCode())->toBe(422)
        ->and($response->json('code'))->toBe('VALIDATION')
        ->and($response->json('errors.plan'))->toBeArray();
});

test('the billing portal redirects owners without a Stripe customer back to billing', function (): void {
    [$tenant, $ignored] = billingTenantOwner();

    $response = $this->get('/billing/portal');

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain(route('billing', absolute: false));
});
