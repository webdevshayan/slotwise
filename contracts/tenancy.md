# Tenancy Contracts

Single DB, row-level tenancy. Every tenant-owned row carries `tenant_id`; every query is scoped.
Trust boundary: a request may only ever see the one tenant it resolved.

## BelongsToTenant trait (semantics)
Applied to every tenant-owned model. Two behaviors, both mandatory:

1. **Global scope (read path).** Boot adds `where tenant_id = <current>` to every select/update/delete.
   Current tenant comes from `TenantContext` (singleton, per-request). If context is empty on a
   read/write path that requires a tenant, the scope throws — no silently-unscoped query exists.
2. **Create-time assertion (write path).** A `creating` hook asserts `tenant_id` is set; if not, it
   throws `TenantRequiredException` (500 in prod = bug, not data leak; 422 in tests = missing setup).
   No auto-fill from context here: callers set `tenant_id` explicitly, the assertion is the backstop.
   **Gate:** Pest reflection test: every model in `App\Models` except `Tenant`, `WebhookEvent`,
   `Subscription` uses the trait. Pest: creating a tenant-owned row without tenant_id throws.

`TenantContext` is set by exactly two resolvers (below) and cleared in `terminate` — state never leaks
between requests (critical on serverless, see `docs/decisions/ADR-004`).

## Ownership resolution
| context | resolver | failure |
|---|---|---|
| Public routes (`/{slug}/*`) | slug route param → `tenants.slug` | unknown slug → 404, context stays empty |
| App routes (session) | authenticated user → `users.tenant_id` | unauthenticated → login redirect; user's tenant missing → 500 (invariant broken) |
| Queue jobs | job payload carries `tenant_id`; job re-establishes context before work | missing payload id → job fails loudly, never guesses |
| Webhooks | Stripe customer id → `tenants.stripe_id` inside the handler | unmapped customer → event stored unprocessed, 200 ack (retryable) |

Middleware order on app routes: `auth` → `SetTenantContext`. On public routes: `ResolveTenantFromSlug`.
**Gate:** Pest: middleware unit tests; queue job test asserts context set inside job; Pest grep-style
test forbids models being queried in routes without tenant middleware (static route-scan test).

## The 404-not-403 policy
Cross-tenant access must be indistinguishable from a nonexistent resource: `404 NOT_FOUND`.
Rationale: 403 confirms the resource exists elsewhere — an enumeration oracle for competitor data
(staff lists, client names). 403 is reserved for same-tenant role violations (`ROLE_FORBIDDEN`).

Implementation: the global scope filters the row out; `firstOrFail()` then naturally 404s. No
tenant-aware `authorize()` returns 403 for foreign tenants — policy classes may only 403 on role,
never on tenant mismatch (a foreign tenant id in a request is filtered, not judged).

## Cross-tenant test matrix (Pest: `tests/Feature/TenancyMatrixTest.php`)
Setup: tenants A and B, each with a user-owner, 1 service, 1 staff, 1 client, 1 booked appointment.
Actor = authenticated owner of the tenant shown; action targets tenant B's row.

| # | actor | action | target (B's) | expected |
|---|---|---|---|---|
| 1 | A owner | GET index services | — | sees only A's rows (B's absent from payload) |
| 2 | A owner | GET service/{b} | service | 404 |
| 3 | A owner | PUT service/{b} | service | 404, unchanged |
| 4 | A owner | DELETE service/{b} | service | 404, unchanged |
| 5 | A owner | GET staff/{b} | staff | 404 |
| 6 | A owner | PUT staff/{b} | staff | 404, unchanged |
| 7 | A owner | DELETE staff/{b} | staff | 404, unchanged |
| 8 | A owner | GET appointments/{b} | appointment | 404 |
| 9 | A owner | POST appointments/{b}/cancel | appointment | 404, status still `booked` |
| 10 | A owner | POST appointments/{b}/reschedule | appointment | 404, unchanged |
| 11 | A owner | GET clients index | — | B's client not present |
| 12 | A owner | PUT clients/{b} | client | 404, notes unchanged |
| 13 | A owner | DELETE clients/{b} | client | 404, unchanged |
| 14 | public visitor | POST a/{slug-of-A}/book for B's staff_id | staff | 404 (staff not in A's tenant) |
| 15 | A client signed URL | cancel B's appointment id | appointment | 404 + invalid signature |

**Gates:** every row above is one Pest assertion (15 tests, one file, CI-blocking). Layer 2 of defense:
the reflection trait test (above). Layer 3 of defense: DB FKs + composite indexes per
`contracts/data.md` schema test.

## Deliberately left out
Multi-DB tenancy (rejected — ADR-002), cross-tenant sharing/scheduling between tenants, tenant
impersonation for platform ops (no back-office role in scope).
