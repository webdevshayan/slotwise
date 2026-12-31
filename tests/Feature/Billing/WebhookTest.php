<?php

use App\Enums\TenantPlan;
use App\Mail\PaymentFailed;
use App\Models\Subscription as CashierSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\PlanGate;
use App\Services\Webhooks\ProcessStripeEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Cashier\SubscriptionItem as CashierSubscriptionItem;

/**
 * M9 gate (contracts/billing.md webhook flow): signature pass/fail via the
 * Stripe SDK, replay window, idempotency (same event processed exactly
 * once), missing-secret 503, and plan flips through the queued handler.
 * Signatures are computed locally with the exact Stripe header scheme, so
 * no network is involved. The queue is faked; handler work is exercised by
 * running the job directly (QUEUE_CONNECTION=sync runs it inline, but the
 * fake keeps dispatch counting deterministic).
 */
const WEBHOOK_SECRET = 'whsec_slotwise_test_secret';

function stripeEvent(string $type, array $object, ?int $created = null): array
{
    return [
        'id' => 'evt_'.Str::ulid()->toBase32(),
        'object' => 'event',
        'api_version' => '2024-06-20',
        'created' => $created ?? time(),
        'type' => $type,
        'data' => ['object' => $object],
    ];
}

function subscriptionObject(array $overrides = []): array
{
    return array_merge([
        'id' => 'sub_'.Str::ulid()->toBase32(),
        'object' => 'subscription',
        'status' => 'active',
        'customer' => 'cus_fixture',
        'metadata' => ['name' => 'starter', 'type' => 'starter'],
        'items' => [
            'data' => [
                [
                    'id' => 'si_'.Str::ulid()->toBase32(),
                    'object' => 'subscription_item',
                    'price' => ['id' => 'price_starter_fixture', 'object' => 'price', 'product' => 'prod_fixture'],
                    'quantity' => 1,
                ],
            ],
        ],
        'trial_end' => null,
        'ended_at' => null,
    ], $overrides);
}

/**
 * Delivers a raw JSON body with a Stripe-shaped signature header
 * (t=<ts>,v1=HMAC_SHA256(secret, "<ts>.<body>")). The tests hit the real
 * route — the CSRF exemption for /stripe/webhook is proven implicitly.
 */
function deliverWebhook(string $body, ?string $header = null): TestResponse
{
    $header ??= webhookHeader($body);

    return test()->call(
        'POST',
        '/stripe/webhook',
        [],
        [],
        [],
        ['HTTP_Stripe-Signature' => $header, 'CONTENT_TYPE' => 'application/json'],
        $body,
    );
}

function webhookHeader(string $body, ?int $timestamp = null): string
{
    $timestamp ??= time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, WEBHOOK_SECRET);

    return "t=$timestamp,v1=$signature";
}

/**
 * Delivers an event, then runs the queued handler synchronously over the
 * ledger row (the worker side of the flow).
 */
function processLastEvent(): void
{
    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    (new ProcessStripeEvent($event->event_id))->handle();
}

beforeEach(function (): void {
    config()->set('cashier.webhook.secret', WEBHOOK_SECRET);
    config()->set('slotwise.billing.plans.starter.price', 'price_starter_fixture');
    config()->set('slotwise.billing.plans.pro.price', 'price_pro_fixture');
    Queue::fake();
    Mail::fake();
});

test('a valid signed event is acked, stored in the ledger, and queued', function (): void {
    $event = stripeEvent('customer.subscription.updated', subscriptionObject());

    $response = deliverWebhook((string) json_encode($event));

    expect($response->status())->toBe(200)
        ->and(WebhookEvent::query()->where('event_id', $event['id'])->exists())->toBeTrue();

    Queue::assertPushed(ProcessStripeEvent::class, 1);
    Queue::assertPushed(fn (ProcessStripeEvent $job): bool => $job->eventId === $event['id']);
});

test('a tampered body fails signature verification with 400 SIGNATURE_INVALID', function (): void {
    $event = stripeEvent('customer.subscription.updated', subscriptionObject());
    $signed = (string) json_encode($event);
    $tampered = (string) json_encode(array_merge($event, ['created' => time() + 1]));

    $response = deliverWebhook($tampered, webhookHeader($signed));

    expect($response->status())->toBe(400)
        ->and($response->json('code'))->toBe('SIGNATURE_INVALID');
});

test('a signature from a different secret fails with 400 SIGNATURE_INVALID', function (): void {
    $body = (string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject()));

    $response = deliverWebhook($body, 't='.time().',v1='.hash_hmac('sha256', time().'.'.$body, 'whsec_wrong'));

    expect($response->status())->toBe(400)
        ->and($response->json('code'))->toBe('SIGNATURE_INVALID');
});

test('a missing webhook secret answers 503 UNAVAILABLE without touching the ledger', function (): void {
    config()->set('cashier.webhook.secret', null);

    $body = (string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject()));

    $response = deliverWebhook($body);

    expect($response->status())->toBe(503)
        ->and($response->json('code'))->toBe('UNAVAILABLE')
        ->and(WebhookEvent::query()->count())->toBe(0);
});

test('an event older than the 5-minute replay window is rejected with REPLAY_REJECTED', function (): void {
    Log::spy();
    $event = stripeEvent('customer.subscription.updated', subscriptionObject(), created: time() - 600);

    $response = deliverWebhook((string) json_encode($event));

    expect($response->status())->toBe(400)
        ->and($response->json('code'))->toBe('SIGNATURE_INVALID')
        ->and(WebhookEvent::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => ($context['code'] ?? null) === 'REPLAY_REJECTED'
    );
});

test('customer.subscription.updated flips tenants.plan and syncs Cashier rows', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);
    $subscription = subscriptionObject();

    deliverWebhook((string) json_encode(stripeEvent('customer.subscription.updated', $subscription)));
    processLastEvent();

    $tenant->refresh();
    expect($tenant->plan)->toBe(TenantPlan::Starter)
        ->and($tenant->payment_failed_at)->toBeNull();

    $row = CashierSubscription::query()->where('stripe_id', $subscription['id'])->firstOrFail();
    expect($row->tenant_id)->toBe($tenant->id)
        ->and($row->stripe_status)->toBe('active')
        ->and($row->stripe_price)->toBe('price_starter_fixture')
        ->and(CashierSubscriptionItem::query()->where('subscription_id', $row->id)->count())->toBe(1);
});

test('a trialing subscription keeps its mapped plan from the Stripe price', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);

    deliverWebhook((string) json_encode(stripeEvent(
        'customer.subscription.created',
        subscriptionObject(['status' => 'trialing']),
    )));
    processLastEvent();

    expect($tenant->refresh()->plan)->toBe(TenantPlan::Starter);
});

test('a subscription deletion degrades the tenant to none and stamps ends_at', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture', 'plan' => TenantPlan::Starter]);
    $subscription = subscriptionObject(['status' => 'canceled', 'ended_at' => time()]);

    deliverWebhook((string) json_encode(stripeEvent('customer.subscription.deleted', $subscription)));
    processLastEvent();

    $tenant->refresh();
    expect($tenant->plan)->toBe(TenantPlan::None);

    $row = CashierSubscription::query()->firstOrFail();
    expect($row->stripe_status)->toBe('canceled')
        ->and($row->ends_at)->not->toBeNull();
});

test('an unmapped price never changes tenants.plan (logged, rows still synced)', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture', 'plan' => TenantPlan::Starter]);

    deliverWebhook((string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject([
        'items' => ['data' => [['id' => 'si_x', 'price' => ['id' => 'price_unknown', 'product' => 'prod_x'], 'quantity' => 1]]],
    ]))));
    processLastEvent();

    expect($tenant->refresh()->plan)->toBe(TenantPlan::Starter)
        ->and(CashierSubscription::query()->firstOrFail()->stripe_price)->toBe('price_unknown');
});

test('checkout.session.completed upserts the tenant customer via metadata fallback', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => null]);

    deliverWebhook((string) json_encode(stripeEvent('checkout.session.completed', [
        'id' => 'cs_'.Str::ulid()->toBase32(),
        'object' => 'checkout.session',
        'customer' => 'cus_new',
        'metadata' => ['tenant_id' => (string) $tenant->id],
        'subscription' => 'sub_pending',
    ])));
    processLastEvent();

    expect($tenant->refresh()->stripe_id)->toBe('cus_new');
});

test('the same event replayed is processed exactly once', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);
    $body = (string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject()));

    deliverWebhook($body);
    processLastEvent();
    expect($tenant->refresh()->plan)->toBe(TenantPlan::Starter)
        ->and(WebhookEvent::query()->firstOrFail()->processed_at)->not->toBeNull();

    $response = deliverWebhook($body); // Stripe redelivers the identical event

    expect($response->status())->toBe(200)
        ->and(WebhookEvent::query()->count())->toBe(1);
    Queue::assertPushed(ProcessStripeEvent::class, 1); // processed rows are plain acks
    expect($tenant->refresh()->plan)->toBe(TenantPlan::Starter);
});

test('a redelivery whose processing never completed re-enqueues and recovers', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);
    $body = (string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject()));

    deliverWebhook($body); // job queued but never ran: ledger row unprocessed
    expect(WebhookEvent::query()->firstOrFail()->processed_at)->toBeNull();

    // Second delivery: unique-violation path sees an unprocessed row → re-enqueues.
    $response = deliverWebhook($body);

    expect($response->status())->toBe(200)
        ->and(WebhookEvent::query()->count())->toBe(1);
    Queue::assertPushed(ProcessStripeEvent::class, 2);

    processLastEvent(); // the worker drains the re-enqueued job
    expect(WebhookEvent::query()->firstOrFail()->processed_at)->not->toBeNull()
        ->and($tenant->refresh()->plan)->toBe(TenantPlan::Starter);
});

test('invoice.payment_failed flags the tenant and emails the owner', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);
    User::factory()->for($tenant)->owner()->create(['email' => 'owner@example.test']);

    deliverWebhook((string) json_encode(stripeEvent('invoice.payment_failed', [
        'id' => 'in_'.Str::ulid()->toBase32(),
        'object' => 'invoice',
        'customer' => 'cus_fixture',
    ])));
    processLastEvent();

    expect($tenant->refresh()->payment_failed_at)->not->toBeNull();
    Mail::assertQueued(PaymentFailed::class, 1);
    Mail::assertQueued(fn (PaymentFailed $mail): bool => $mail->hasTo('owner@example.test'));
});

test('unknown event types are stored, acked, and ignored', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture', 'plan' => TenantPlan::Starter]);

    deliverWebhook((string) json_encode(stripeEvent('payout.created', [
        'id' => 'po_'.Str::ulid()->toBase32(),
        'object' => 'payout',
    ])));
    processLastEvent();

    expect(WebhookEvent::query()->firstOrFail()->processed_at)->not->toBeNull()
        ->and($tenant->refresh()->plan)->toBe(TenantPlan::Starter);
});

test('a handler failure leaves processed_at null (containment, no retry storm)', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture']);
    $body = (string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject()));

    deliverWebhook($body);
    Log::spy();
    // Force the sync to throw mid-handling. Dropping subscription_items
    // (not subscriptions) keeps this dialect-neutral: on PostgreSQL the
    // subscriptions table is protected by subscription_items' FK, so its
    // plain DROP would fail before the handler even ran.
    Schema::drop('subscription_items');

    $event = WebhookEvent::query()->firstOrFail();
    (new ProcessStripeEvent($event->event_id))->handle();

    expect(WebhookEvent::query()->firstOrFail()->processed_at)->toBeNull();

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context): bool => ($context['code'] ?? null) === 'WEBHOOK_HANDLER_FAILED'
    );
});

test('a Starter tenant flips to Pro when the webhook maps the Pro price', function (): void {
    $tenant = Tenant::factory()->create(['stripe_id' => 'cus_fixture', 'plan' => TenantPlan::Starter]);
    $proPrice = config('slotwise.billing.plans.pro.price');

    deliverWebhook((string) json_encode(stripeEvent('customer.subscription.updated', subscriptionObject([
        'items' => ['data' => [['id' => 'si_pro', 'price' => ['id' => $proPrice, 'product' => 'prod_fixture'], 'quantity' => 1]]],
    ]))));
    processLastEvent();

    expect($tenant->refresh()->plan)->toBe(TenantPlan::Pro)
        ->and(PlanGate::remindersEnabled($tenant))->toBeTrue();
});
