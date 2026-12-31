# Billing Contracts

Stripe Checkout subscriptions via Laravel Cashier (billable: `Tenant`). Starter **$19/mo**, Pro
**$49/mo**, **14-day trial**. Prices are the product contract — not statistics; they are fixed
constants in `config()` mirrored in Stripe price IDs (`STRIPE_PRICE_STARTER`, `STRIPE_PRICE_PRO`).

## Plans and gating matrix
Trial: `tenants.trial_ends_at = now + 14 days` set at onboarding; trial grants Starter-level features.
`plan` transitions: `none → starter|pro` only via webhook (never user input); trial expiry with no
subscription returns the tenant to `none`.

| capability | none / expired trial | starter | pro |
|---|---|---|---|
| Public booking page | banner: "subscription required", bookings blocked | on | on |
| Staff seats | 0 new | max 3 (creation of 4th blocked) | unlimited |
| Appointments / month | 0 new | max 200 (new bookings blocked at cap) | unlimited |
| Reminder emails | off | off (rows created, not sent) | on |
| Billing portal + invoices | view only | on | on |

Enforcement: `EnsurePlanAllows` middleware/policy layer — seat and appointment caps checked at
create-time, reminder sending checked in the dispatcher. Public page degrades gracefully (banner +
existing appointments still visible in dashboard; no data deleted).
**Gates:** one Pest test per matrix cell (e.g. Starter tenant's 4th staff → 403 PLAN_LIMITED;
201st appointment → blocked; Pro tenant unaffected; trial tenant behaves as starter).

## Checkout flow
1. Owner POSTs `/billing/checkout {plan}` (auth + owner role).
2. Tenant (not user) is the billable: Cashier `newSubscription($plan, $priceId)` → Checkout session
   (subscription mode); if `trial_ends_at` is in the future it is passed so Stripe honors the
   remaining trial; success/cancel URLs point back to `/billing`.
3. App never trusts the redirect back — plan flips only on webhook (below).
**Gates:** Pest with Cashier/Stripe fakes: checkout session created with correct price + tenant
customer; staff role → 403 ROLE_FORBIDDEN.

## Webhook flow — POST /stripe/webhook
1. **Signature verify** with `hash_equals` via Stripe SDK / Cashier (`constructEvent` on
   `Stripe-Signature` header + raw body). Fail → 400 SIGNATURE_INVALID. Missing
   `STRIPE_WEBHOOK_SECRET` → 503 UNAVAILABLE + log (config error must not fake-verify).
2. **Replay window:** reject events older than 5 minutes (event `created` timestamp vs now) →
   400 SIGNATURE_INVALID (same envelope; logged with code REPLAY_REJECTED).
3. **Idempotency:** INSERT INTO `webhook_events (provider, event_id, payload)`; unique violation on
   `event_id` → already seen → ack 200, do nothing. `processed_at` set after the handler succeeds.
4. **Queue:** the verified event is pushed to the queue and processed asynchronously (Horizon locally;
   on Vercel the GH heartbeat drains it — see ADR-004). Endpoint returns 200 fast.
5. **Handled events:** `checkout.session.completed`, `customer.subscription.created/updated/deleted`
   (map Stripe price → plan, upsert `tenants.stripe_id`, set `plan`), `invoice.payment_failed`
   (flag tenant, email owner). Unknown types: stored + acked, ignored.
6. Failures: handler exceptions leave `processed_at` null → Stripe retries; idempotency makes
   redelivery safe.
**Gates:** Pest: valid signature passes (fixture-signed), tampered body fails, duplicate event_id
processed once (second call no-ops), replayed > 5-min event rejected, secret missing → 503,
subscription.updated flips `tenants.plan` (queued job asserted).

## Subscription ↔ data model mapping
`subscriptions`/`subscription_items` per Cashier (billable morph → Tenant). `tenants.plan` is the
denormalized gating source of truth read by app code; Cashier rows hold billing detail. Only the
webhook handler (and the trial-expiry reconciler) writes `tenants.plan`.
Reconciler: scheduled job re-marks expired trials (`trial_ends_at < now AND plan = none` stays; trial
exiry itself is checked at gate-time — no write needed unless a subscription exists).
**Gate:** Pest: expired-trial tenant's booking POST → blocked with plan banner; active subscription +
expired trial → starter/pro per Stripe price.

## Deliberately left out
One-off payments, coupons/promo codes, per-seat proration policies (Cashier defaults), multi-currency
(tenant.currency fixed `usd` in v1), dunning beyond Stripe's native retries + payment_failed email.
