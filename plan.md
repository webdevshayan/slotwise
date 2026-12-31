# Slotwise — Build Plan

Multi-tenant appointment booking. Laravel 12 + Inertia v2 (React 18, TS strict) + Tailwind + shadcn/ui,
single DB with row-level tenancy, Pest, PHPStan max, Pint. Milestones build on each other; each names
its contract, test gate, and acceptance criteria.

Shared gates (every milestone): `vendor/bin/pest` green · `vendor/bin/phpstan analyse --level=max` clean ·
`vendor/bin/pint --test` clean · `composer audit` zero CRIT/HIGH. CI runs Pest on sqlite **and** pgsql
(dialect-neutrality gate, see `contracts/data.md`).

## M0 — Tooling baseline (prerequisite)
**Ships:** Pest replaces the skeleton's PHPUnit (pest + pest-plugin-laravel installed, tests/ migrated),
PHPStan max in CI, Pint in CI, `composer audit` gate, sqlite+pgsql CI matrix, docker-compose for
Redis+Horizon locally.
**Contract:** `contracts/data.md` (migration rules). **Gate:** CI workflow runs all four checks.
**Acceptance:** green CI on an empty app; `pest` runs (trivial passing test); `migrate:fresh` + `migrate:rollback`
succeed on both dialects.

## M1 — Auth + tenant onboarding wizard with demo seed
**Ships:** register (creates tenant + owner in one transaction, 14-day trial window, demo seed:
1 service, 2 staff, weekly availability, sample clients/appointments), login/logout, session cookie
HttpOnly/Secure/SameSite=Lax, session rotation on login, bcrypt cost >= 12, `BelongsToTenant` trait +
`TenantContext` (foundation for all later milestones).
**Contract:** `contracts/api.md` (auth routes), `contracts/tenancy.md`, `contracts/data.md`.
**Gate:** Pest feature: register creates tenant+owner atomically; login rotates session id; bcrypt cost
assertion; wrong-password 422; tenancy scope smoke test. Browser journey (Laravel Dusk/Pest browser):
register → wizard → land on dashboard.
**Acceptance:** a new tenant completes wizard and sees seeded demo data; no tenant-owned row can be
created without `tenant_id` (throws, tested).

## M2 — Services + staff CRUD
**Ships:** owner-scoped services (name, duration_min, price, buffer_min) and staff (title, color,
optional linked user) CRUD via Inertia; validation; per-tenant uniqueness of names is *not* enforced
across tenants.
**Contract:** `contracts/api.md` (services/staff routes), `contracts/data.md`.
**Gate:** Pest feature: CRUD happy path + validation failures; cross-tenant 404 for service/staff
read-update-delete (subset of tenancy matrix); PHPStan max on new models.
**Acceptance:** owner manages services/staff; staff linked to a user can log in and see only their
tenant's data.

## M3 — Availability rules (weekly template, breaks, buffers, blackouts)
**Ships:** per-staff weekly template (one window per weekday), per-date exceptions (day off, or
`custom_window` replacing the template — breaks modeled as gaps between windows), service buffers,
availability computation service shared by booking page and dashboard.
**Contract:** `contracts/booking.md` (availability computation), `contracts/api.md`.
**Gate:** Pest unit: computation over template + exceptions + buffers, including DST-ambiguous dates;
Pest feature: CRUD on rules/exceptions, tenant-scoped.
**Acceptance:** computed slots respect weekly windows, day-off/custom-window exceptions, and buffers;
a break window yields no bookable slots inside it.

## M4 — Public booking page `/{slug}` with Inertia SSR
**Ships:** SSR-rendered public page per tenant slug: tenant branding, services, staff, date picker,
live slot list (`GET /{slug}/slots`), booking form. Unknown slug → 404. No tenant data leaks via
props (only the resolved tenant's).
**Contract:** `contracts/api.md` (public routes), `contracts/booking.md` (slot list semantics).
**Gate:** Pest browser journey: pick service → staff → date → slot → form; Pest: unknown slug 404,
props contain only resolved-tenant rows; SSR smoke test (HTML contains tenant name).
**Acceptance:** a visitor can complete the flow and land on a signed confirmation page.

## M5 — Atomic booking with 3-layer defense
**Ships:** `POST /{slug}/book` — transaction + `SELECT ... FOR UPDATE` + in-transaction overlap
re-validation + composite unique `(tenant_id, staff_id, starts_at)`; unique-violation caught and
mapped to friendly SLOT_TAKEN 422 (never 500); rate limit 5/min/IP; client record create-or-reuse
(only this route writes `clients.notes_encrypted` inputs).
**Contract:** `contracts/booking.md` (algorithm), `contracts/api.md`, `contracts/data.md` (index).
**Gate:** Pest feature: parallel-booking race simulation (two workers, same slot → exactly one success
on sqlite and pgsql); slot-taken returns 422 SLOT_TAKEN; 6th request in a minute → 429.
**Acceptance:** double-booking is impossible under concurrency; the loser sees a friendly error.

## M6 — Client + staff dashboards (today list, week calendar)
**Ships:** owner/staff dashboard: today's appointment list and week calendar (Inertia, week pagination);
client-facing management surfaces = signed confirmation page with cancel/reschedule links (no client
login in scope). Plan gating hooks called but unenforced until M9.
**Contract:** `contracts/api.md` (dashboard routes), `contracts/tenancy.md` (signed-URL policy).
**Gate:** Pest feature: today list shows only current tenant + correct date window; week calendar
paginates; signed cancel URL rejected when tampered/expired.
**Acceptance:** staff sees the day at a glance; a public client can cancel/reschedule from the email link.

## M7 — Appointment lifecycle + audit log
**Ships:** state machine `booked → done | cancelled | no_show` (transitions enforced server-side),
reschedule = booked→booked with new times; every state change writes `audit_log` (actor, diff_json);
audit viewer page for owners.
**Contract:** `contracts/booking.md` (state machine + audit entry contract).
**Gate:** Pest feature: every legal transition writes exactly one audit row with correct diff; every
illegal transition (e.g. cancelled→done) rejected 422 TRANSITION_INVALID; no audit row is written on
failed transitions.
**Acceptance:** full history of any appointment is reconstructable from `audit_log`.

## M8 — .ics invite emailed on book
**Ships:** queued Mailable on booking success (dashboard + public + reschedule) with `text/calendar`
attachment (METHOD:REQUEST, UTC times, UID `appointment-{id}@{slug}`); reminder row created with the
email; reminder dispatcher sends due reminders once (idempotent).
**Contract:** `contracts/booking.md` (.ics + reminders contracts).
**Gate:** Pest feature: mail fake asserts attachment MIME/UID/UTC times; reminder created exactly once;
dispatcher sends each due reminder once, sets `sent_at`, skips already-sent.
**Acceptance:** every booking produces a calendar-invite email; reminders fire exactly once.

## M9 — Stripe subscriptions + plan gating
**Ships:** Stripe Checkout (Starter $19/mo, Pro $49/mo), 14-day trial set at onboarding, billing portal,
plan gating matrix enforced (staff seats, monthly appointments, reminder emails), webhook handler with
signature verification + idempotency + 5-min replay window, queued processing.
**Contract:** `contracts/billing.md`.
**Gate:** Pest feature: webhook signature pass/fail (hash_equals), duplicate `event_id` processed once,
replayed event > 5 min rejected, plan changes flip gating; gating matrix: one test per cell
(e.g. Starter tenant blocked from 4th staff).
**Acceptance:** upgrading unlocks features immediately after webhook; trial expiry degrades gracefully.

## M10 — Tenant scoping enforced at DB + app + test levels
**Ships:** final hardening pass: full cross-tenant matrix green (12+ cases), reflection gate asserting
every tenant-owned model uses `BelongsToTenant`, DB-level FK + index audit test, `TenancyContext` never
unset in app requests (middleware gate), security headers checklist.
**Contract:** `contracts/tenancy.md` (matrix + gates), `contracts/data.md` (DB gates).
**Gate:** Pest `TenancyMatrixTest` (full matrix), Pest reflection test over models, Pest schema test
enumerating required composite indexes, PHPStan max on entire app.
**Acceptance:** zero unscoped model queries (phpstan + reflection proof); every matrix case returns 404,
never 403 or data.

## Explicitly out of scope
Multi-language, mobile app, chat, AI features (per spec). See each contract's "left out" notes.
