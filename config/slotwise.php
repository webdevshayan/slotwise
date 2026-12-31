<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Slotwise app configuration (contracts/*.md tunables)
    |--------------------------------------------------------------------------
    |
    | Business constants referenced by the contracts. Values here are the
    | single source of truth — app code reads config(), never literals.
    |
    */

    // Onboarding trial window in days (contracts/billing.md).
    'trial_days' => 14,

    // Minimum account password length.
    'password_min_length' => 12,

    // Slug rules per contracts/data.md: ^[a-z0-9-]{3,40}$ + reserved words.
    'slug_regex' => '/^[a-z0-9-]{3,40}$/',
    'slug_max_attempts' => 25,
    'reserved_slugs' => [
        'www', 'api', 'admin', 'app', 'login', 'register', 'logout',
        'dashboard', 'calendar', 'services', 'staff', 'appointments',
        'clients', 'billing', 'audit-log', 'stripe', 'webhook', 'webhooks',
        'health', 'live', 'ready', 'up', 'mail', 'storage', 'assets',
        'static', 'cron', 'slots', 'settings', 'account',
    ],

    // Rate limits per contracts/api.md (requests per minute).
    'rate_limits' => [
        'auth' => 10,
        // Public booking page + slots (contracts/api.md public routes).
        'public' => 60,
        // POST /{slug}/book — 5/min/IP (contracts/booking.md step 1). Env
        // override exists for concurrency tests that must exercise the
        // booking algorithm, not the throttle.
        'book' => (int) env('SLOTWISE_RATE_LIMIT_BOOK', 5),
        // Signed client cancel/reschedule actions (contracts/api.md).
        'signed' => 10,
    ],

    // Availability computation per contracts/booking.md: slots beyond this
    // horizon (days) are dropped.
    'booking_horizon_days' => 30,

    // Reminders contract: one row per appointment at creation, scheduled at
    // starts_at minus this many hours (app-config constant, contracts/booking.md).
    'reminder_offset_hours' => 24,

    // Signed client links (confirmation / cancel / reschedule) lifetime in
    // minutes (contracts/tenancy.md signed-URL policy).
    'client_link_ttl_minutes' => 10080,

    // Audit viewer pagination (contracts/api.md GET /audit-log).
    'audit_page_size' => 25,

    // Dashboard appointment list pagination (contracts/api.md GET /appointments).
    'appointments_page_size' => 50,

    // Demo seed shape used by onboarding and tenant:seed-demo.
    'demo' => [
        'service_count' => 3,
        'staff_count' => 2,
        'client_count' => 2,
        'appointment_count' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Billing + plan gating (M9, contracts/billing.md)
    |--------------------------------------------------------------------------
    |
    | The plan gating matrix, verbatim from the contract. Prices are the
    | product contract: fixed constants mirrored in Stripe price IDs via env
    | (STRIPE_PRICE_STARTER / STRIPE_PRICE_PRO) — never statistics. `null`
    | caps mean unlimited. Trial tenants grant Starter-level features; an
    | expired trial with no subscription degrades to `none`.
    |
    */

    'billing' => [
        // Webhook replay window: events older than this are rejected
        // (REPLAY_REJECTED) — contracts/billing.md webhook flow step 2.
        'webhook_replay_window_seconds' => 300,

        'plans' => [
            'none' => [
                'price' => null,
                'staff_seats' => 0,
                'monthly_appointments' => 0,
                'reminders' => false,
            ],
            'starter' => [
                'price' => env('STRIPE_PRICE_STARTER'),
                'staff_seats' => 3, // creation of the 4th is blocked
                'monthly_appointments' => 200, // the 201st is blocked
                'reminders' => false, // rows created, never sent
            ],
            'pro' => [
                'price' => env('STRIPE_PRICE_PRO'),
                'staff_seats' => null,
                'monthly_appointments' => null,
                'reminders' => true,
            ],
        ],
    ],
];
