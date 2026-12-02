<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Pure Bearer-token API — cookie-based auth is intentionally disabled,
    | so supports_credentials stays false. The Sanctum csrf-cookie path is
    | kept only because it is commonly present in default Laravel installs;
    | it is never used by this project.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Comma-separated list in .env — split and trim here.
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://localhost:5174'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Content-Type',
        'Authorization',
        'X-Request-Id',
        'X-Device-Id',
        'Accept',
    ],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => (int) env('CORS_MAX_AGE', 0),

    // Pure Bearer token — do NOT share cookies across origins.
    'supports_credentials' => false,
];
