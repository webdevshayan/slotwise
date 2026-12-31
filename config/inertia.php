<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Page components live in resources/js/pages once the React frontend is
    | scaffolded (ADR-005, shadcn/ui). While only backend milestones exist,
    | `ensure_pages_exist` stays opt-in via env so server-side tests can run
    | without a built bundle; flip it to true when pages land.
    |
    */

    'pages' => [

        'ensure_pages_exist' => (bool) env('INERTIA_ENSURE_PAGES_EXIST', false),

        'paths' => [

            resource_path('js/Pages'),

        ],

        'extensions' => [

            'js',
            'jsx',
            'ts',
            'tsx',

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | assertInertia() component assertions resolve page files under
    | pages.paths + pages.extensions; controlled by pages.ensure_pages_exist.
    |
    */

    'testing' => [

        'ensure_pages_exist' => (bool) env('INERTIA_ENSURE_PAGES_EXIST', false),

    ],

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering (M4 owns the SSR setup)
    |--------------------------------------------------------------------------
    */

    'ssr' => [

        'enabled' => (bool) env('INERTIA_SSR_ENABLED', false),

        'runtime' => env('INERTIA_SSR_RUNTIME', 'node'),

        'ensure_runtime_exists' => (bool) env('INERTIA_SSR_ENSURE_RUNTIME_EXISTS', false),

        'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),

        'timeout' => env('INERTIA_SSR_TIMEOUT'),

        'ensure_bundle_exists' => (bool) env('INERTIA_SSR_ENSURE_BUNDLE_EXISTS', false),

        'throw_on_error' => (bool) env('INERTIA_SSR_THROW_ON_ERROR', false),

    ],

];
