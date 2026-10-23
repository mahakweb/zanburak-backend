<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'broadcasting/auth'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'],

    /*
    | You cannot use '*' with credentials. Prefer explicit origins via env or patterns.
    | Example .env:
    | CORS_ALLOWED_ORIGINS=http://localhost:3000,http://127.0.0.1:3000,https://zanburak.ir,https://www.zanburak.ir
    */
    'allowed_origins' => array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000,http://127.0.0.1:3000,http://localhost:3001,http://127.0.0.1:3001')))),

    // Local HTTP is development-only. Production zanburak.ir origins must be HTTPS.
    'allowed_origins_patterns' => array_values(array_filter([
        env('APP_ENV') === 'production' ? null : '#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#',
        '#^https://([a-z0-9-]+\.)*zanburak\.ir$#i',
    ])),

    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-XSRF-TOKEN', 'X-Auth-Mode', 'Accept', 'Origin', 'X-Zanburak-Player'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Allow cookies (credentials) to be sent with cross-origin requests
    'supports_credentials' => true,

];
