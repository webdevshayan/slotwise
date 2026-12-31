<?php

namespace App\Models;

use Laravel\Cashier\Subscription as CashierSubscription;

/**
 * Slotwise's Cashier subscription row (contracts/data.md: Cashier's standard
 * subscriptions table, billable → Tenant). Rows are written ONLY by
 * App\Services\Webhooks\SubscriptionSyncer (the webhook path); gating reads
 * `tenants.plan`, never these rows. Deliberately NOT tenant-scoped —
 * scoping flows through tenants.stripe_id (see the reflection gate
 * exclusions).
 */
final class Subscription extends CashierSubscription {}
