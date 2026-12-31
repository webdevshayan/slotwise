# Architecture

Slotwise: Laravel 12 monolith, Inertia v2 (React 18 + TS strict) + shadcn/ui, single DB row-level
tenancy, queues via Redis/Horizon (self-host) or GH-Actions heartbeat drain (Vercel).

## System diagram

```
                        ┌──────────────────── deploy topologies ────────────────────┐
                        │                                                            │
  Visitor ──┐           │  ┌─ Vercel (serverless) ──────────────┐  ┌─ Self-host ───┐  │
            │           │  │  Laravel (HTTP) + Inertia SSR      │  │  Laravel      │  │
  Owner ────┼─ HTTPS ───┼─▶│  sessions / auth / rate limits     │  │  + Horizon    │  │
            │           │  └───────┬───────────────────┬────────┘  │  (docker-     │  │
  Staff ────┘           │          │                   │           │   compose)    │  │
                        │   PDO (dialect-neutral)   │ enqueue   └──────┬────────┘  │
                        └───────────┼───────────────────┼──────────────────┼───────────┘
                                    ▼                   ▼                  │
                     ┌────────────────────┐   ┌──────────────────┐          │
                     │  Single DB         │   │  Redis queue     │◀─────────┘
                     │  Turso (prod)      │   │  (local: docker) │
                     │  pgsql (CI/local)  │   └────────┬─────────┘
                     │  sqlite (tests)    │            │ drained by
                     └────────────────────┘            ▼
                                        ┌─────────────────────────────┐
                                        │  Vercel: GH Actions heartbeat│
                                        │  every 5 min:                │
                                        │  queue:work --stop-when-empty│
                                        │  + reminder dispatcher       │
                                        └─────────────────────────────┘
```

## Request paths

```
Public booking                    App (dashboard)                  Stripe
GET /{slug}                       GET /dashboard|/calendar          POST /stripe/webhook
  └ ResolveTenantFromSlug         └ auth → SetTenantContext         └ verify sig (hash_equals)
        │                               │                                 │
        ▼                               ▼                                 ▼
  TenantContext(slug)            TenantContext(users.tenant_id)    webhook_events row (idempotency)
        │                               │                                 │
        ▼                               ▼                                 ▼
  GET /{slug}/slots  ──▶ availability engine (template + exceptions ─▶ queue handler maps
  POST /{slug}/book  ──▶ booking algorithm (ADR-003): txn + FOR UPDATE    customer→tenant,
                              + overlap re-check + UNIQUE(tenant_id,       sets tenants.plan)
                              staff_id, starts_at) → 201 | 422 SLOT_TAKEN
```

- Public and app paths share the same tenancy scope (`BelongsToTenant` global scope); every
  tenant-owned query is filtered, every create asserts `tenant_id` (`contracts/tenancy.md`).
- Cross-tenant access returns 404 (never 403) — filtered rows look like missing rows.
- Booking commits synchronously in the request; email/reminders are queued after commit (never in
  the transaction).

## Queue / webhook flow

```
booked ──after commit──▶ queue: BookingConfirmed mail (.ics)      Stripe event ─▶ webhook HTTP
                        queue: reminder row (created in txn)                        │
                                                                verify + replay-window + idempotent insert
Horizontal: GH heartbeat (Vercel) or Horizon worker (self-host)              │
  ├─ send .ics mails (idempotent, retries)                            enqueue StripeEvent job
  ├─ send due reminders once (sent_at guard)                                 │
  └─ process Stripe events (checkout.session.completed,              map price → tenants.plan
     customer.subscription.*, invoice.payment_failed)                (plan gating matrix)
```

Failure posture: mail/reminder/webhook handlers are retry-safe (idempotency keys: unique index on
webhook_events.event_id, reminders unique + sent_at guard). `/ready` reports queue staleness so a
dead heartbeat trips the enterprise monitor.

## Tenancy resolution (single rule)

Every request resolves exactly one tenant into `TenantContext`, from one of: URL slug (public),
session user (app), job payload (queue), Stripe customer (webhook). Anything that cannot resolve a
tenant 404s, fails closed, or fails loudly — it never falls back to unscoped access.
Three enforcement layers: app scope + create assertion + DB FK/composite indexes
(`contracts/tenancy.md`, `contracts/data.md`).

## Deploy topology

| surface | Vercel | self-host (docker-compose) |
|---|---|---|
| Web + SSR | serverless PHP runtime | php-fpm / octane |
| Queues | GH Actions heartbeat (5 min) | Horizon |
| Scheduler | heartbeat | Horizon scheduler |
| DB | Turso (provisioned via GH Actions) | any PDO-compatible |
| Sessions/queue | Redis (managed) | Redis container |

## Document map
`plan.md` (milestones) · `contracts/data.md` (schema) · `contracts/api.md` (routes) ·
`contracts/tenancy.md` (scoping + matrix) · `contracts/booking.md` (booking core) ·
`contracts/billing.md` (Stripe) · `docs/decisions/ADR-001..005` (why).
