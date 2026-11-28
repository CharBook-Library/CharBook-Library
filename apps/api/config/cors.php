<?php

$developmentOrigins = env('APP_ENV', 'production') === 'production'
    ? []
    : ['http://localhost:3000', 'http://127.0.0.1:3000'];

$configuredOrigins = array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
);

return [
    'paths' => ['api/*', 'auth/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_filter([
        ...$developmentOrigins,
        env('FRONTEND_URL'),
        ...$configuredOrigins,
    ]))),

    // Preview deployments must be listed explicitly in CORS_ALLOWED_ORIGINS.
    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Origin', 'X-Requested-With'],

    'exposed_headers' => ['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Retry-After'],

    'max_age' => 3600,

    // Authentication uses Bearer tokens, not cross-origin session cookies.
    'supports_credentials' => false,
];
