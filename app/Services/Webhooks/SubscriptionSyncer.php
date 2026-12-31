<?php

namespace App\Services\Webhooks;

use App\Enums\TenantPlan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\SubscriptionItem;

/**
 * Maps Stripe subscription webhooks onto the data model (contracts/billing.md
 * "Subscription ↔ data model mapping"): upserts Cashier's
 * subscriptions/subscription_items rows and recomputes `tenants.plan` from
 * Stripe price → plan mapping. Only this webhook path (and nothing else)
 * writes `tenants.plan`.
 */
final class SubscriptionSyncer
{
    /**
     * Stripe statuses that keep a tenant on its subscribed plan. Everything
     * else (past_due, unpaid, canceled, incomplete, incomplete_expired) —
     * or a deleted subscription — degrades the tenant to `none` unless
     * another live subscription remains (graceful degradation, plan.md M9).
     */
    private const ACTIVE_STATUSES = ['active', 'trialing'];

    /**
     * @param  array<array-key, mixed>  $subscription  the Stripe subscription object
     */
    public static function sync(Tenant $tenant, array $subscription): void
    {
        $subscriptionId = $subscription['id'] ?? null;

        if (! is_string($subscriptionId) || $subscriptionId === '') {
            Log::warning('Stripe subscription payload carries no id — ignored.', [
                'code' => 'WEBHOOK_PAYLOAD_MALFORMED',
            ]);

            return;
        }

        // Atomic: the Cashier rows and the plan flip are one unit — a
        // mid-sync failure (or a crashed worker) must never leave a half-
        // synced tenant behind. The nested transaction is a savepoint when
        // one is already open, so a failed statement rolls back to it
        // instead of poisoning the surrounding transaction on PostgreSQL
        // (25P02) — the handler's catch-then-continue containment depends
        // on the connection staying usable after the throw.
        DB::transaction(function () use ($tenant, $subscriptionId, $subscription): void {
            $row = self::upsertSubscriptionRow($tenant, $subscriptionId, $subscription);
            self::syncItems($row, $subscription);
            self::syncTenantPlan($tenant);
        });
    }

    /**
     * Stripe price id → TenantPlan, per the fixed price contract in
     * config/slotwise.php. Unknown prices return null (logged upstream).
     */
    public static function planForPrice(?string $priceId): ?TenantPlan
    {
        $plans = config('slotwise.billing.plans');

        if (! is_array($plans) || $priceId === null) {
            return null;
        }

        foreach ($plans as $name => $settings) {
            if (is_string($name) && is_array($settings) && ($settings['price'] ?? null) === $priceId) {
                return TenantPlan::from($name);
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     */
    private static function upsertSubscriptionRow(Tenant $tenant, string $subscriptionId, array $subscription): Subscription
    {
        $metadata = is_array($subscription['metadata'] ?? null) ? $subscription['metadata'] : [];
        $items = self::firstItem($subscription);
        $type = is_string($metadata['name'] ?? null) ? $metadata['name'] : 'default';

        /** @var Subscription $row */
        $row = Subscription::query()->updateOrCreate(
            ['stripe_id' => $subscriptionId],
            [
                'tenant_id' => $tenant->id,
                'type' => $type,
                'stripe_status' => self::stringValue($subscription['status'] ?? null),
                'stripe_price' => $items['price_id'],
                'quantity' => is_int($items['quantity'] ?? null) ? $items['quantity'] : null,
                'trial_ends_at' => self::timestampToCarbon($subscription['trial_end'] ?? null),
                'ends_at' => self::timestampToCarbon($subscription['ended_at'] ?? null),
            ],
        );

        return $row;
    }

    /**
     * Extracts the first item's price/quantity from the payload.
     *
     * @param  array<array-key, mixed>  $subscription
     * @return array{price_id: string|null, quantity: int|null, items: list<mixed>}
     */
    private static function firstItem(array $subscription): array
    {
        $items = $subscription['items'] ?? null;
        $data = is_array($items) ? $items['data'] ?? null : null;
        $data = is_array($data) ? array_values($data) : [];
        $first = is_array($data[0] ?? null) ? $data[0] : null;
        $price = is_array($first['price'] ?? null) ? $first['price'] : [];
        $priceId = $price['id'] ?? null;

        return [
            'price_id' => is_string($priceId) ? $priceId : null,
            'quantity' => is_int($first['quantity'] ?? null) ? $first['quantity'] : null,
            'items' => $data,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     */
    private static function syncItems(Subscription $row, array $subscription): void
    {
        $items = self::firstItem($subscription)['items'];
        $seen = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_array($item['price'] ?? null)) {
                continue;
            }

            $seen[] = $item['id'];

            SubscriptionItem::query()->updateOrCreate(
                ['stripe_id' => $item['id']],
                [
                    'subscription_id' => $row->id,
                    'stripe_product' => self::stringValue($item['price']['product'] ?? null),
                    'stripe_price' => self::stringValue($item['price']['id'] ?? null),
                    'quantity' => is_int($item['quantity'] ?? null) ? $item['quantity'] : null,
                ],
            );
        }

        // Items removed on Stripe (e.g. plan change) must not linger; a
        // malformed payload never wipes existing rows.
        if ($seen !== []) {
            $row->items()->whereNotIn('stripe_id', $seen)->delete();
        }
    }

    /**
     * Recomputes `tenants.plan` from the tenant's Cashier rows (single
     * write site for the gating source of truth). Clears the payment
     * failure flag when a live subscription exists again.
     */
    public static function syncTenantPlan(Tenant $tenant): void
    {
        $active = $tenant->subscriptions()
            ->whereIn('stripe_status', self::ACTIVE_STATUSES)
            ->whereNull('ends_at')
            ->first();

        if ($active === null) {
            $tenant->forceFill(['plan' => TenantPlan::None])->save();

            return;
        }

        $priceId = $active->getAttribute('stripe_price');
        $plan = self::planForPrice(is_string($priceId) ? $priceId : null);

        if ($plan === null) {
            Log::warning('Stripe subscription carries an unmapped price — plan unchanged.', [
                'code' => 'PRICE_UNMAPPED',
                'stripe_price' => $priceId,
                'subscription' => $active->getAttribute('stripe_id'),
            ]);

            return;
        }

        $tenant->forceFill(['plan' => $plan, 'payment_failed_at' => null])->save();
    }

    private static function timestampToCarbon(mixed $unixTimestamp): ?Carbon
    {
        return is_int($unixTimestamp) ? Carbon::createFromTimestamp($unixTimestamp, 'UTC') : null;
    }

    /**
     * String contract on a payload field; empty string for non-strings
     * (Cashier columns are non-null strings here).
     */
    private static function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
