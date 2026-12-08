<?php

declare(strict_types=1);

$configuredOrigins = (string) env('CORS_ALLOWED_ORIGINS', env('APP_URL', 'http://malon.test'));
$allowedOrigins = array_values(array_filter(array_map('trim', explode(',', $configuredOrigins))));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Restrict cross-origin browser requests strictly to explicit application
    | origins configured via CORS_ALLOWED_ORIGINS / APP_URL rather than an
    | unrestricted wildcard origin. Mobile native clients use Bearer tokens.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-CSRF-TOKEN', 'X-Requested-With', 'Idempotency-Key', 'X-Request-ID'],

    'exposed_headers' => ['Retry-After'],

    'max_age' => 300,

    'supports_credentials' => false,

];
