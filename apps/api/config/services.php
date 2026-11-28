<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        'callback_url' => env('GOOGLE_CALLBACK_URL'),
        'mobile_redirect' => env('GOOGLE_MOBILE_REDIRECT_URI', 'charbookreact://auth/callback'),
    ],

    /*
    | Google Books API (opcional â€” sin key tienes quota pero te puede dar 429).
    | Crea una key en https://console.cloud.google.com â†’ enable "Books API"
    | y mete GOOGLE_BOOKS_API_KEY en .env para tener quota generosa.
    */
    'google_books' => [
        'key' => env('GOOGLE_BOOKS_API_KEY'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'publishable' => env('STRIPE_PUBLISHABLE_KEY'),
        'live_transactions_enabled' => (bool) env('STRIPE_LIVE_TRANSACTIONS_ENABLED', false),
    ],

    'identity' => [
        'order' => array_values(array_filter(array_map('trim', explode(',', (string) env('IDENTITY_PROVIDERS', 'didit,shufti'))))),
    ],

    'didit' => [
        'api_key' => env('DIDIT_API_KEY'),
        'webhook_secret' => env('DIDIT_WEBHOOK_SECRET'),
        'workflow_id' => env('DIDIT_WORKFLOW_ID'),
        'monthly_cap' => (int) env('DIDIT_MONTHLY_CAP', 30),
    ],

    'shufti' => [
        'client_id' => env('SHUFTI_CLIENT_ID'),
        'secret_key' => env('SHUFTI_SECRET_KEY'),
        'monthly_cap' => (int) env('SHUFTI_MONTHLY_CAP', 10),
    ],

    /*
    | Anuncios recompensados (SSV). El callback servidor-a-servidor viene firmado
    | por el proveedor; su firma se verifica con App\Contracts\AdSsvVerifier ANTES
    | de acreditar monedas. Sin un proveedor real enlazado (ssv_provider='null' →
    | NullAdSsvVerifier) el flujo es FAIL-CLOSED: en producción no se acredita nada.
    | Para conectar AdMob: implementar AdMobSsvVerifier (ECDSA con las claves de
    | https://www.gstatic.com/admob/reward/verifier-keys.json) y poner ADS_SSV_PROVIDER=admob.
    */
    'ads' => [
        'ssv_provider' => env('ADS_SSV_PROVIDER', 'null'),
    ],

    'ssr' => [
        'key' => env('API_SSR_KEY'),
        'global_per_minute' => (int) env('API_SSR_GLOBAL_PER_MINUTE', 3000),
    ],

];
