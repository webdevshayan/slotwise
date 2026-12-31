<?php

namespace App\Services\Webhooks;

use App\Mail\PaymentFailed;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Queued Stripe event handler (contracts/billing.md webhook flow step 4,
 * ADR-004: DB queue drained by workers / GH heartbeat). Loaded by event_id
 * from the webhook_events ledger, processed once (processed_at guard), with
 * job-throw containment: any handler failure is caught + logged and
 * processed_at stays null, so Stripe's redelivery re-queues through the
 * controller's idempotency recovery path — no retry storm from the queue.
 */
final class ProcessStripeEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly string $eventId) {}

    public function handle(): void
    {
        $event = WebhookEvent::query()->where('event_id', $this->eventId)->first();

        if ($event === null || $event->processed_at !== null) {
            return; // already handled (or unknown) — idempotent no-op
        }

        try {
            $this->process($event);

            $event->forceFill(['processed_at' => now()])->save();
        } catch (Throwable $error) {
            Log::error('Stripe event processing failed — will re-process on redelivery.', [
                'code' => 'WEBHOOK_HANDLER_FAILED',
                'event_id' => $this->eventId,
                'error' => $error->getMessage(),
            ]);
        }
    }

    private function process(WebhookEvent $event): void
    {
        $payload = $event->eventPayload();
        $data = is_array($payload) ? $payload['data'] ?? null : null;
        $type = is_array($payload) ? $payload['type'] ?? null : null;
        $object = is_array($data) ? $data['object'] ?? null : null;

        if (! is_string($type) || ! is_array($object)) {
            Log::warning('Stripe event payload unreadable — stored but ignored.', [
                'code' => 'WEBHOOK_PAYLOAD_MALFORMED',
                'event_id' => $event->event_id,
            ]);

            return;
        }

        match (true) {
            $type === 'checkout.session.completed' => $this->checkoutCompleted($object),
            str_starts_with($type, 'customer.subscription.') => $this->subscriptionChanged($object),
            $type === 'invoice.payment_failed' => $this->paymentFailed($object),
            default => null, // unknown types: stored + acked, ignored
        };
    }

    /**
     * @param  array<array-key, mixed>  $session  checkout.session object
     */
    private function checkoutCompleted(array $session): void
    {
        $tenant = $this->resolveTenant($session);

        if ($tenant === null) {
            Log::warning('Stripe checkout session for an unknown tenant — ignored.', [
                'code' => 'WEBHOOK_TENANT_UNRESOLVED',
                'customer' => $session['customer'] ?? null,
            ]);

            return;
        }

        // Cashier sets stripe_id at session creation; this upsert is the
        // safety net for sessions created without a prior customer record.
        if ($tenant->stripe_id === null && is_string($session['customer'] ?? null)) {
            $tenant->forceFill(['stripe_id' => $session['customer']])->save();
        }
    }

    /**
     * @param  array<array-key, mixed>  $subscription  customer.subscription object
     */
    private function subscriptionChanged(array $subscription): void
    {
        $tenant = $this->resolveTenant($subscription);

        if ($tenant === null) {
            Log::warning('Stripe subscription for an unknown tenant — ignored.', [
                'code' => 'WEBHOOK_TENANT_UNRESOLVED',
                'customer' => $subscription['customer'] ?? null,
            ]);

            return;
        }

        SubscriptionSyncer::sync($tenant, $subscription);
    }

    /**
     * @param  array<array-key, mixed>  $invoice  invoice object
     */
    private function paymentFailed(array $invoice): void
    {
        $tenant = $this->resolveTenant($invoice);

        if ($tenant === null) {
            Log::warning('Stripe payment failure for an unknown tenant — ignored.', [
                'code' => 'WEBHOOK_TENANT_UNRESOLVED',
                'customer' => $invoice['customer'] ?? null,
            ]);

            return;
        }

        $tenant->forceFill(['payment_failed_at' => now()])->save();

        $owner = $tenant->owners()->first();

        if ($owner === null) {
            Log::warning('Tenant has no owner to notify about the payment failure.', [
                'code' => 'WEBHOOK_OWNER_UNRESOLVED',
                'tenant_id' => $tenant->id,
            ]);

            return;
        }

        Mail::to($owner->email)->queue(new PaymentFailed($tenant->name));
    }

    /**
     * Stripe customer → tenant (ARCHITECTURE.md webhook tenancy path),
     * falling back to the tenant_id metadata Slotwise sets on checkout.
     *
     * @param  array<array-key, mixed>  $object
     */
    private function resolveTenant(array $object): ?Tenant
    {
        $customerId = $object['customer'] ?? null;

        if (is_string($customerId) && $customerId !== '') {
            $tenant = Tenant::query()->where('stripe_id', $customerId)->first();

            if ($tenant instanceof Tenant) {
                return $tenant;
            }
        }

        $metadata = $object['metadata'] ?? null;
        $tenantId = is_array($metadata) ? $metadata['tenant_id'] ?? null : null;

        if (is_numeric($tenantId)) {
            return Tenant::query()->find((int) $tenantId);
        }

        return null;
    }
}
