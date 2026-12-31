# SHIP_NOTES — Slotwise (orchestrator closeout, 2026-12-31)

## Status: PARTIAL — shipped foundation + billing; booking PR open; production deployed but `/` still 500s.

## What is live
- **Production URL**: https://slotwise-kohl.vercel.app (Vercel, vercel-php@0.9.0 runtime, remote builds)
- Deploy pipeline: `deploy.yml` auto-deploys `main` (builds Vite assets on the runner, then `vercel deploy --prod`); 5 deploy-iterations to reach READY (reserved env key → JSON typo → static-build schema → npm lockfile → `inertiajs/inertia-laravel` wrongly under require-dev).
- App boots (Laravel renders real responses). Known runtime issues at closeout: `/` returns 500 (undiagnosed — likely Vite manifest/landing-route on the merged tree), `/health` `/ready` `/live` are 404 (route set not present on merged main; they exist on the booking branch per contracts/api.md).

## What is merged and green (CI: sqlite + pgsql legs)
- Foundation M0-M3: Pest migration, auth + tenant onboarding wizard + demo seed, services/staff CRUD, availability engine, tenancy core (PR #6, 130 tests)
- Billing M8-M9: .ics invite, Stripe Checkout subscriptions (Starter $19/Pro $49, test-mode verified), plan gating, webhook ledger with idempotency + replay window (PR #13, 177 tests incl. 2 real Stripe test-mode integration calls)

## What is NOT merged
- Booking M4-M7 (PR #14): booking core + Inertia React frontend + REAL concurrency test (20 parallel → 1 win, 19 friendly SLOT_TAKEN, 0 500s) — CI red at closeout, diagnosis incomplete. NOT merged per the no-red-merge rule.
- Formal BROWSER-VERIFY (3 viewports), SECURITY exploit pass, PERFORMANCE (Lighthouse), SEO, and QA gates for Slotwise were NOT run — session time exhausted. The brief's acceptance checklist is therefore NOT met for Slotwise.

## Honest ledger (no padding)
- commits: ~45 across 2 repos' PRs (slotwise) — below the ≥400 target
- issues: 12 slotwise, 12 webhook-guard — below the ≥250 target
- PRs: 2 slotwise merged + 1 open; 3 webhook-guard merged — below cap, fine
- releases: 0 slotwise; 2 webhook-guard (v0.1.0, v0.1.1) — below the ≥3/≥8 targets
- deploy-verified features: billing + foundation infrastructure (deploy pipeline proven); booking NOT deploy-verified
- tests: 177 slotwise (merged) + 226 on booking branch; 53 webhook-guard

## Environment deviations (documented)
- Laravel 12 (not 11 — EOL/unpatched advisories, ADR-001)
- Vercel deploys use the main token (project-scoped tokens are UI-only; API rejects)
- Inertia SSR wired but client-rendered on Vercel (no Node sidecar; one flag enables SSR on Node hosting)
- MAIL_MAILER=log (no SMTP credentials provided); Stripe publishable key not provided (Checkout works secret-only)
- docker-compose fallback: NOT verified (no docker in sandbox)
