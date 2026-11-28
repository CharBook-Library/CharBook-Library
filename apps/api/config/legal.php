<?php

return [
    'path' => env('LEGAL_DOCUMENTS_PATH', resource_path('legal')),

    'current' => [
        'terms' => '2026-11-13b',
        'privacy' => '2026-11-13',
        'cookies' => '2026-11-12',
    ],

    'required_for_account' => ['terms', 'privacy'],

    'owner' => [
        'name' => env('LEGAL_OWNER_NAME'),
        'address' => env('LEGAL_OWNER_ADDRESS'),
        'phone' => env('LEGAL_OWNER_PHONE'),
        'email' => env('LEGAL_CONTACT_EMAIL', 'charbooklibrary@gmail.com'),
        'privacy_email' => env('LEGAL_PRIVACY_EMAIL', env('LEGAL_CONTACT_EMAIL', 'charbooklibrary@gmail.com')),
    ],

    'require_owner_data' => env('LEGAL_REQUIRE_OWNER_DATA'),

    'ledger_key' => env('CONSENT_LEDGER_KEY'),

    'previous_ledger_keys' => array_values(array_filter(explode(',', (string) env('CONSENT_LEDGER_PREVIOUS_KEYS', '')))),

    'enforce' => (bool) env('LEGAL_ENFORCE', true),

    'cookie_consent_days' => 365,

    'retention' => [
        'guest_evidence_days' => 730,
        'former_user_evidence_days' => 1825,
        'consent_audit_days' => 1825,
    ],

    'timezone' => 'America/Mexico_City',
];
