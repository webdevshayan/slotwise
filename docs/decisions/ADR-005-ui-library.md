# ADR-005: UI component library — shadcn/ui

**Date:** 2026-12-31 · **Status:** Accepted

## Context
The spec offers shadcn/ui or Radix as the single component library. Slotwise's UI surface: public
booking page (SSR, conversion-critical), dashboards (dense data: today list, week calendar), settings
forms. Small team, no dedicated designer, Tailwind already chosen, Inertia v2 + React 18 + TS strict.

## Decision
**shadcn/ui everywhere** (pages, dashboards, forms, dialogs, toasts). Radix primitives remain an
implementation detail under shadcn — Radix is never imported directly in feature code; components are
vendored into the repo via the shadcn CLI and customized in place.

## Consequences
- One visual system, one import path; no mixed-primitive inconsistency.
- Copy-in ownership: components are repo code (auditable, style-gated by Pint/TS strict), upgradeable
  via the CLI diff.
- Cost: slightly more setup than a packaged library; repaid by full control over the booking page's
  conversion-critical design.
- Domain justification: **salon owners judge the product by the booking page a client sees on a phone —
  a consistent, accessible, fully-customizable component system is the cheapest way to look
  professional without a design team.**

**Gates:** ESLint/TS-strict import rule (no direct `@radix-ui/*` imports outside `components/ui/*`);
browser journeys (M4/M6) assert the flows, not pixel details.
