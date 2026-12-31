# ADR-001: Laravel 12 instead of the spec's Laravel 11

**Date:** 2026-12-31 · **Status:** Accepted

## Context
The feature spec names Laravel 11. Every Laravel 11.x release line now carries unpatched security
advisories; `composer audit` blocks it, which violates the project's own zero-CRIT/HIGH gate.
Laravel 12 is the actively patched superset: identical structure, Inertia v2 support, Cashier
compatible.

## Decision
Build on Laravel 12 (already the skeleton baseline in this repo). Document the deviation here rather
than silently changing the spec.

## Consequences
- CI gate `composer audit` passes; an EOL framework would fail it on day one.
- No migration cost: Laravel 11-era docs/examples remain applicable.
- Spec reviewers must read this ADR before flagging the version mismatch.
- Domain justification: **a booking platform stores client PII (names, emails, phone numbers); running
  it on a framework with unpatched CVEs is an unacceptable liability.**

**Gate:** `composer audit` in CI (zero CRIT/HIGH) + composer.lock pins `^12.0`.
