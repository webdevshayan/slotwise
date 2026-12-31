# API Contracts

All routes live in `routes/web.php` (Inertia app — no separate JSON API surface except the endpoints
marked JSON). CSRF on all non-GET state changes except the Stripe webhook (signature is its auth).
Auth column: `—` public, `session` (owner/staff role noted), `signed` (Laravel signed URL).

## Error envelope (JSON endpoints and Inertia JSON fallbacks)
```json
{"error": "Human-readable message", "code": "MACHINE_CODE"}
```
Inertia page flows additionally receive field errors via the shared `errors` bag; status codes are
identical in both modes.

| code | status | when |
|---|---|---|
| VALIDATION | 422 | field validation failed |
| SLOT_TAKEN | 422 | unique-index violation on booking (never a 500) |
| TRANSITION_INVALID | 422 | illegal lifecycle transition |
| NOT_FOUND | 404 | unknown slug/record **or any cross-tenant access** (404-not-403 policy) |
| UNAUTHENTICATED | 401 | JSON endpoints; Inertia redirects to /login |
| ROLE_FORBIDDEN | 403 | same-tenant role violation (e.g. staff hits owner-only billing) |
| PLAN_LIMITED | 403 | plan gating blocked the action |
| RATE_LIMITED | 429 | throttle exceeded (Retry-After header set) |
| SIGNATURE_INVALID | 400 | webhook signature or replay window failed |
| UNAVAILABLE | 503 | readiness probe failure or webhook secret missing |

## Health / readiness (enterprise gate — JSON, no auth, no throttling)
| route | checks | 200 body | failure |
|---|---|---|---|
| GET /live | app booted | `{"status":"ok"}` | never fails unless process dead |
| GET /ready | DB reachable + migrations current + reminder/webhook queues not stale | `{"status":"ok","checks":{"db":true,"migrations":true,"queue":true}}` | 503 `{"status":"fail","checks":{...false}}` |
| GET /health | aggregate of /ready + versions | `{"status":"ok","app":"x","migrations":"y"}` | 503 same shape |

**Gate:** Pest feature tests assert 200/503 shapes; enterprise monitor targets /ready.

## Public routes
| method + path | auth | limit | request | response / status |
|---|---|---|---|---|
| GET /{slug} | — | 60/min/IP | — | Inertia SSR page (tenant, services, staff); 404 unknown slug |
| GET /{slug}/slots?service_id&staff_id&date | — | 60/min/IP | query params | JSON `{slots:["09:00",...]}`; 404 unknown slug; 422 VALIDATION |
| POST /{slug}/book | — | **5/min/IP** | `{service_id, staff_id, starts_at, client:{name,email,phone}}` | 201 JSON `{appointment_id, confirm_url}` or Inertia 303 → confirmation; 422 SLOT_TAKEN/VALIDATION; 429 |
| GET /{slug}/appointments/{id}?signature= | signed | 60/min/IP | — | confirmation page w/ cancel+reschedule actions; 403 signed-URL failure (tamper ≠ tenancy) |
| POST /{slug}/appointments/{id}/cancel | signed | 10/min/IP | — | 303 + email; 422 TRANSITION_INVALID |
| POST /{slug}/appointments/{id}/reschedule | signed | 10/min/IP | `{starts_at}` | 303; 422 SLOT_TAKEN / TRANSITION_INVALID |

**Gate:** Pest per route incl. throttle counts (6th book → 429) and signed-URL tamper tests.

## Auth routes
| method + path | limit | notes |
|---|---|---|
| GET /register · POST /register | 10/min/IP | POST `{tenant_name, slug, name, email, password}` → creates tenant+owner+trial+demo seed in one transaction |
| GET /login · POST /login | **10/min/IP** | POST `{email, password}`; session id rotated on success; bcrypt cost ≥ 12 verify |
| POST /logout | session | rotates session id again |

**Gate:** Pest: login throttle (11th → 429), session rotation assertion, register atomicity.

## App routes (session auth; owner+staff unless noted)
| method + path | role | request → response |
|---|---|---|
| GET /dashboard | owner, staff | Inertia: today list (tenant timezone) |
| GET /calendar?week= | owner, staff | Inertia: week calendar, `week` paginates |
| GET/POST /services · GET/PUT/DELETE /services/{id} | owner | service fields; 404 cross-tenant |
| GET/POST /staff · GET/PUT/DELETE /staff/{id} | owner | staff fields (user_id optional link) |
| GET/PUT /staff/{id}/availability | owner | weekly rules array (7 rows) |
| POST/DELETE /staff/{id}/exceptions | owner | `{date, is_off?, custom_window?}` |
| GET /appointments?from&to&staff_id&status | owner, staff | Inertia list + filters |
| POST /appointments | owner, staff | dashboard booking → 422 SLOT_TAKEN path identical to public |
| POST /appointments/{id}/reschedule · /cancel · /complete · /no-show | owner, staff | lifecycle transitions, audited |
| GET /audit-log | owner | paged audit entries |

## Billing routes
| method + path | role | notes |
|---|---|---|
| GET /billing | owner | plan, trial, invoices summary |
| POST /billing/checkout | owner | `{plan: starter|pro}` → Stripe Checkout session URL; PLAN_LIMITED n/a; trial honored |
| GET /billing/portal | owner | 303 → Stripe Customer Portal |
| POST /stripe/webhook | — (signature) | see `contracts/billing.md`; no CSRF; SIGNATURE_INVALID 400 |

## Rate limits (summary)
Login 10/min/IP · register 10/min/IP · booking 5/min/IP · signed cancel/reschedule 10/min/IP ·
public GETs + authenticated app routes 60/min/IP (framework default throttle). Limits are named
Laravel limiter keys — **Gate:** Pest throttling tests per key; CI fails if a route lacks its named
limiter (static route-scan test).

## Deliberately left out
Client login/accounts (public flows use signed URLs), JSON API tokens, pagination beyond standard
Inertia paging, CORS configuration (single-origin app).
