# ADR-003: Booking concurrency — 3-layer defense

**Date:** 2026-12-31 · **Status:** Accepted

## Context
Public booking means two visitors can race for the same slot. A double booking is the worst possible
failure for a booking product: two people arrive, one has no appointment. Dialects differ (sqlite for
dev/tests, pgsql locally, Turso/libsql in prod), so no single mechanism is portable and provable alone.

## Decision
Every booking mutation runs in one DB transaction with three independent defenses:
1. `SELECT ... FOR UPDATE` on the staff's overlapping appointment rows (pessimistic lock; a no-op
   on sqlite, where single-writer serialization fills that role).
2. In-transaction overlap re-validation **after** the lock (template + exceptions + buffers), so
   mid-flight rule changes and stale page data cannot slip through.
3. Composite UNIQUE(`tenant_id`,`staff_id`,`starts_at`) — the dialect-independent guarantee. The
   violation is caught and mapped to a friendly 422 SLOT_TAKEN, never a 500.

## Consequences
- Correctness does not depend on any single layer or dialect; layer 3 is always on.
- Layer 3 spans all statuses: re-booking the exact same (staff, instant) is rejected even post-cancel
  (accepted, documented in `contracts/data.md`).
- Slot grid remains offerable at high latency; the cost is one extra round-trip per booking.
- Domain justification: **a double-booked slot means a real client standing in a salon with no chair —
  belt, braces, and a third lock.**

**Gates:** Pest concurrency race test on sqlite + pgsql; unique-violation→422 mapping test; both CI-blocking.
