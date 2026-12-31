# ADR-002: Single DB with row-level tenancy (not multi-DB)

**Date:** 2026-12-31 · **Status:** Accepted

## Context
Multi-tenant appointment booking. Two viable tenancy models: one database per tenant, or one database
with `tenant_id` rows scoped in the app. Tenant count is expected to be many small businesses
(a salon's data is tiny); platform-level operations need aggregate views.

## Decision
Single database, row-level tenancy: `tenant_id` on every tenant-owned table, `BelongsToTenant` global
scope + create-time assertion (`contracts/tenancy.md`), composite unique indexes including `tenant_id`
(`contracts/data.md`), 404-not-403 on cross-tenant access.

## Consequences
- One migration, one backup, one schema — no per-tenant migration fan-out.
- Cross-tenant operations (platform reporting) are plain SQL.
- Risk shifts to app-layer scoping discipline; mitigated by three enforcement layers
  (scope + assertion + DB FK/index) and the 15-case `TenancyMatrixTest`.
- Database-level RLS is not relied on (dialect-neutral requirement: sqlite/pg/Turso).
- Domain justification: **our tenants are independent small businesses whose only shared need is the
  platform itself — one schema keeps ops and onboarding trivial while app-level scoping keeps their
  data isolated.**

**Gates:** `TenancyMatrixTest` (15 cases), reflection trait test, composite-index schema test (CI-blocking).
