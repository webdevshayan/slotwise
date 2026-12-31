# Booking Contracts

Booking algorithm, availability computation, lifecycle state machine, audit entries, .ics, reminders.

## POST /{slug}/book — step-by-step algorithm
1. **Throttle** `book:5/min/IP` → 6th request within 60s: 429 RATE_LIMITED.
2. **Resolve tenant** by slug; unknown → 404. Resolve service + staff within tenant; mismatch → 404.
3. **Validate** fields (422 VALIDATION): `starts_at` aligned to computed slot grid (step 5 of
   availability), in the future, within the resolved window.
4. **Begin DB transaction.**
5. **Lock** (`SELECT ... FOR UPDATE`): lock the staff's appointment rows overlapping
   `[starts_at - max_buffer, starts_at + duration + max_buffer]`. Dialect note: sqlite (local/tests)
   has no row locks — its single-writer serialization makes the transaction itself the lock; pgsql/Turso
   take row locks. This is why the defense has three layers: the index (layer c) is the only
   dialect-independent guarantee.
6. **Re-validate overlap inside the transaction** (post-lock): reject if any `booked` row for this staff
   overlaps `[starts_at, ends_at + service.buffer_min]` or violates the new service's own buffer against
   neighbors. Re-reads availability (template + exceptions) so a rule changed mid-flight is honored.
7. **Create** appointment (`status=booked`, `source=public|dashboard`) + get-or-create client +
   write audit row `appointment.booked` + create reminder row — all inside the transaction.
8. **Commit.** On `UniqueConstraintViolationException` (layer c, catches everything layers a/b missed,
   incl. the exact-instant re-booking trade-off in `contracts/data.md`): rollback, return
   **422 SLOT_TAKEN** with friendly message "That slot was just taken — pick another." Never a 500.
9. **After commit:** queue `BookingConfirmed` mail (.ics, M8) via the queue; respond 201 JSON
   `{appointment_id, confirm_url}` / Inertia 303 → signed confirmation page.

**Gates:** Pest race test (two concurrent workers booking the same slot: exactly one 201, one
SLOT_TAKEN — run on sqlite and pgsql); Pest: unique-violation path returns 422 (fake by pre-inserting
a colliding row inside a locked step); Pest: 429 on 6th call; Pest: audit row + reminder row present
after success and absent after failure.

## Availability computation (shared by slot list, dashboard, booking validation)
Inputs: tenant timezone, date, service (`duration_min`, `buffer_min`), staff.
1. Start from weekly template window for that weekday (`availability_rules`).
2. Override with the date's `availability_exceptions`: `is_off` → empty; `custom_window` → replaces
   template. Breaks are gaps between windows in `custom_window`.
3. Subtract existing `booked` appointments as blocks `[starts_at, ends_at + their service buffer]`.
4. Candidate slots step across remaining free windows at `duration_min` granularity; a slot is
   offerable only if `[t, t + duration + buffer]` fits entirely inside a window and clears all blocks
   (buffer required on both sides of an existing appointment).
5. Slots in the past or beyond the horizon (30 days) are dropped; times returned in tenant timezone.
Deterministic and pure — same inputs, same output. **Gate:** Pest unit tests: template-only day,
day-off exception, custom-window with lunch gap, buffer pushing a slot past window end, DST-ambiguous
date, double-buffered adjacent appointments.

## Appointment lifecycle state machine
States: `booked` → `done | cancelled | no_show`. Transitions (server-enforced):

| from | to | allowed actor | audit action |
|---|---|---|---|
| booked | done | owner, staff | `appointment.completed` |
| booked | cancelled | owner, staff, client (signed URL) | `appointment.cancelled` |
| booked | no_show | owner, staff | `appointment.no_show` |
| booked | booked | owner, staff, client (signed URL) | `appointment.rescheduled` (diff: starts_at/ends_at) |

`done`, `cancelled`, `no_show` are terminal — any transition from them is 422 TRANSITION_INVALID.
Cancelled rows stay for history (unique-index trade-off in `contracts/data.md`); rebooking is a new row.
Reschedule reuses the full booking algorithm (lock + re-validate + unique catch) and also emails .ics.
**Gates:** Pest: each legal transition (actor per table) succeeds + writes exactly one audit row with
the listed action; each illegal transition 422 with no audit row written.

## audit_log entry contract (every state change)
```json
{"action":"appointment.cancelled","subject_type":"appointment","subject_id":123,
 "user_id":7,"diff_json":{"before":{"status":"booked"},"after":{"status":"cancelled"}}}
```
- `diff_json`: only changed top-level fields, `before`/`after` objects; reschedule diffs include
  `starts_at` + `ends_at` (UTC ISO-8601).
- `user_id` is null for public signed-URL actions; the actor kind is recoverable from
  `source` + route context recorded in `diff_json._actor` (`"client"` | `"staff"` | `"owner"` | `"system"`).
- Written **in the same transaction** as the state change (audit never lost, never orphaned).
**Gate:** Pest per transition (above) + Pest: audit viewer page renders entries only for own tenant.

## .ics email-on-book contract
Queued `BookingConfirmed` mailable after every successful book/reschedule (public + dashboard).
- Attachment: `text/calendar; method=REQUEST`, filename `invite.ics`, UTF-8.
- `UID:appointment-{id}@{tenant-slug}` (stable — reschedule updates the same UID),
  `DTSTAMP` = now UTC, `DTSTART`/`DTEND` = UTC (`...Z`), `SUMMARY` = service name,
  `ORGANIZER` = tenant name/mailbox, `ATTENDEE` = client email.
- Send failure never fails the booking (queue retries; appointment already committed).
**Gate:** Pest with Mail::fake: one queued mail per booking; assertion on attachment MIME, UID format,
UTC times; reschedule re-sends with same UID and new times.

## Reminders contract
- One `reminders` row per appointment at creation: `channel=email`,
  `scheduled_for = starts_at - 24h` (default offset; app-config constant, not per-tenant setting).
- Idempotent creation via UNIQUE(`tenant_id`,`appointment_id`,`channel`,`scheduled_for`).
- Dispatcher (Horizon scheduler locally / GH heartbeat drain on Vercel) sends rows where
  `scheduled_for <= now AND sent_at IS NULL`, sets `sent_at` after send; a row is never sent twice
  (unique row + `sent_at` guard + idempotency on requeue).
- Gated by plan (see `contracts/billing.md`): Starter tenants' reminder rows are created but not sent.
- Cancellation/no-show voids the reminder (row deleted or `sent_at` stays null and dispatcher skips
  non-booked appointments — implemented as the skip, simplest and audit-friendly).
**Gates:** Pest: reminder row on booking; duplicate creation attempt ignored; dispatcher sends once
(assert `sent_at` set, second run sends nothing); Starter plan reminder not sent; cancelled appointment
skipped.

## Deliberately left out
"Any available staff" auto-matching (client must pick a staff member), SMS reminders (email only),
cancellation cutoff policies (no cutoff in v1), recurring-appointment series, waitlists.
