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
    ],

    // Availability computation per contracts/booking.md: slots beyond this
    // horizon (days) are dropped.
    'booking_horizon_days' => 30,

    // Demo seed shape used by onboarding and tenant:seed-demo.
    'demo' => [
        'service_count' => 3,
        'staff_count' => 2,
        'client_count' => 2,
        'appointment_count' => 4,
    ],
];
