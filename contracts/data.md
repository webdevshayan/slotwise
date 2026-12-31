# Data Contracts

Source of truth for all Slotwise tables. Conventions, per-table specs, migration rules, and the gates
that enforce each rule.

## Conventions
- PKs: `id` auto-increment. All tables carry `created_at`/`updated_at`.
- Money: integers in minor units (cents). No floats.
- Enums: string columns validated at the app layer (PHP enums backed by string). No DB-native enum
  types — keeps sqlite / pgsql / Turso dialect-neutral. **Gate:** CI Pest matrix runs every migration
  and the full suite on sqlite and pgsql.
- `*_at` columns: UTC timestamps. `start_time`/`end_time`: TIME (HH:MM:SS). `date`: DATE.
- Every tenant-owned table has `tenant_id` FK → `tenants.id` (indexed, ON DELETE CASCADE) and every
  uniqueness constraint includes `tenant_id`. Two documented exceptions: `users.email` (global login
  identity — auth lookup happens before a tenant is known) and `webhook_events.event_id`
  (provider-global idempotency key).
- JSON columns stored as TEXT with app-layer JSON validation (dialect-neutral).
- FKs declared inline with `->constrained()`; `down()` drops children before parents.

## Additions beyond the spec's named columns (explicit, not silent)
- `tenants.timezone` (string, default `UTC`) — booking-page display and .ics generation need it.
- `tenants.currency` (string, default `usd`) — Stripe Checkout and price display.
- `reminders.tenant_id` — denormalized FK so reminder scoping matches every other tenant-owned table.
- `users.email` UNIQUE (global) — login identity; rationale above.

## Tables

### tenants
| column | type | rules |
|---|---|---|
| id | bigint pk | |
| name | string | required |
| slug | string | UNIQUE, regex `^[a-z0-9-]{3,40}$`, reserved-word list checked app-side |
| plan | string | `none\|starter\|pro`, default `none`; app enum; set only by webhook handler |
| stripe_id | string nullable | Stripe customer id, UNIQUE where not null |
| trial_ends_at | timestamp nullable | set at onboarding = now + 14 days |
| timezone | string | default `UTC` |
| currency | string | 3-letter, default `usd` |

### users
| column | type | rules |
|---|---|---|
| id | bigint pk | |
| tenant_id | bigint FK tenants | NOT NULL, indexed, cascade |
| name | string | required |
| email | string | UNIQUE (global login identity), lowercase-normalized app-side |
| role | string | `owner\|staff\|client`, default `staff` |
| password | string | bcrypt cost >= 12 — **Gate:** Pest assertion on hashes produced by app |

### services
id, tenant_id (FK, indexed), name (string), duration_min (int 5–480), price (int, cents, >= 0),
buffer_min (int 0–120, default 0).
Uniqueness: none beyond tenant scoping (names may repeat within a tenant — no index).
**Gate:** Pest: validation ranges; two tenants may hold identical names.

### staff
id, tenant_id (FK, indexed), user_id (nullable FK users, UNIQUE per tenant: composite
UNIQUE(`tenant_id`,`user_id`)), title (string), color (string, hex validated app-side).

### availability_rules
id, tenant_id (FK, indexed), staff_id (FK staff), weekday (int 0–6), start_time TIME, end_time TIME.
UNIQUE(`tenant_id`,`staff_id`,`weekday`) — one window per weekday per staff. `start_time < end_time`
validated app-side. **Gate:** Pest: second window for same weekday rejected 422.

### availability_exceptions
id, tenant_id (FK, indexed), staff_id (FK staff), date DATE, is_off (bool, default false),
custom_window (nullable JSON: array of `{start,end}` window objects, HH:MM:SS).
UNIQUE(`tenant_id`,`staff_id`,`date`) — one exception per staff per date.
Semantics: `is_off=true` → day off; else `custom_window` (if present) replaces the weekly template;
absent both → template applies. Breaks = gaps between windows inside `custom_window`.

### appointments
| column | type | rules |
|---|---|---|
| id | bigint pk | |
| tenant_id | bigint FK | indexed, cascade |
| staff_id | bigint FK staff | required |
| service_id | bigint FK services | required |
| client_id | bigint FK clients | required |
| starts_at / ends_at | timestamps | UTC; `ends_at = starts_at + duration_min` |
| status | string | `booked\|done\|cancelled\|no_show`, default `booked` |
| source | string | `public\|dashboard\|system` |

UNIQUE(`tenant_id`,`staff_id`,`starts_at`) — the booking 3rd-layer defense. Trade-off (deliberate,
mirrored in `contracts/booking.md`): the index spans all statuses, so re-booking the exact same
`(staff, starts_at)` instant is rejected even after cancellation; overlap *logic* still treats only
`booked` rows as occupied, so any other slot around a cancelled appointment is bookable.
Indexes: (`tenant_id`,`starts_at`) for today lists; (`tenant_id`,`client_id`).

### clients
id, tenant_id (FK, indexed), name, email (nullable, normalized), phone (nullable),
notes_encrypted (nullable TEXT, Laravel `encrypted` cast).
UNIQUE(`tenant_id`,`email`) — multiple NULL emails allowed. Never exposed to public routes.
**Gate:** Pest: stored ciphertext differs from plaintext; decryption only via model.

### subscriptions
Cashier's standard `subscriptions` + `subscription_items` migrations (billable morph → `Tenant`).
Columns per Cashier: billable morphs, `stripe_id` UNIQUE, `stripe_status`, `stripe_price`, `quantity`,
`trial_ends_at`, `ends_at`. Not tenant-owned-unique; scoping flows through `tenants.stripe_id`.

### webhook_events
id, provider (string, default `stripe`), event_id (string, **UNIQUE** — idempotency key),
payload (TEXT JSON), processed_at (nullable timestamp). No tenant FK: events arrive before tenant
resolution (handler maps Stripe customer → tenant).

### audit_log
id, tenant_id (FK, indexed), user_id (nullable FK users — null for public/actor-less actions),
action (string, dotted, e.g. `appointment.cancelled`), subject_type (string morph class),
subject_id (bigint), diff_json (TEXT JSON).
Indexes: (`tenant_id`, subject_type, subject_id), (`tenant_id`, `created_at`). Append-only: no
update/delete endpoints, no model mutators for these — **Gate:** Pest: no update path exists; CI grep
blocks `AuditLog::update|->delete()` on the model.

### reminders
id, tenant_id (FK, indexed), appointment_id (FK appointments), channel (string, default `email`),
scheduled_for (timestamp), sent_at (nullable timestamp).
UNIQUE(`tenant_id`, `appointment_id`, `channel`, `scheduled_for`) — idempotent reminder creation.
Dispatcher only sends rows where `scheduled_for <= now AND sent_at IS NULL`.

## Reversible-migration rules
1. One concern per migration; `down()` is the exact inverse of `up()`.
2. No data mutation in schema migrations; data backfills are separate reversible commands/seeders.
3. New columns land nullable or with defaults (expand–migrate–contract across releases).
4. `down()` drops children tables/columns before parents; FKs inline via `constrained()`.
5. Schema changes never rename in place within one release (add new → migrate data → drop old later).
6. Enum-like columns stay strings; changing a value set is a new migration adding a check-free column
   migration only if needed — app-layer validation handles it otherwise.
**Gates:** CI Pest job: `migrate:fresh` then `migrate:rollback --step=<all>` then `migrate` succeeds on
sqlite and pgsql; Pest schema test enumerates the required indexes above (fails if one is missing).
