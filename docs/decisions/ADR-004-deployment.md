# ADR-004: Deployment topology — Vercel serverless + GH Actions heartbeat + Horizon self-host

**Date:** 2026-12-31 · **Status:** Accepted

## Context
Web must deploy serverless (Vercel): no long-running PHP workers exist there, so `queue:work`,
Horizon, and schedulers cannot run. Production DB is Turso (provisioned via GH Actions — its
management API is unreachable from the build sandbox). Self-hosted deployments (docker-compose) need
real workers. Jobs must never be lost in either topology.

## Decision
- **Vercel:** web + Inertia SSR; queue drains via a GitHub-Actions heartbeat every 5 minutes calling
  `php artisan queue:work --stop-when-empty`; scheduled work (reminder dispatcher) rides the same
  heartbeat as `schedule:run` equivalent.
- **Self-host (docker-compose):** Horizon for queues + scheduler — same code paths, worker flag flips.
- Turso via an HTTP-backed PDO-compatible connection; all data-layer code stays dialect-neutral.
- Per-request `TenantContext` (stateless tenancy — no in-memory leakage between serverless invocations).

## Consequences
- Queue latency on Vercel is up to ~5 min — acceptable for email (.ics, reminders), never relied on
  inside the booking transaction (which commits synchronously).
- Heartbeat misses are visible: `/ready` reports queue staleness (enterprise gate).
- Turso driver is the main new infrastructure risk; the sqlite+pgsql CI matrix keeps the app portable
  if the driver path changes.
- Domain justification: **a small-tenant SaaS cannot staff 24/7 ops; serverless web plus a heartbeat
  drain keeps emails flowing without running a single always-on server.**

**Gates:** `/ready` queue-staleness check (Pest), heartbeat workflow in CI, dialect matrix (sqlite+pgsql).
