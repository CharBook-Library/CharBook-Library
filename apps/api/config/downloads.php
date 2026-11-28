<?php

return [
    'disk' => env('DOWNLOADS_DISK', 'local'),
    'link_ttl_minutes' => (int) env('DOWNLOADS_LINK_TTL_MINUTES', 10),
    'file_ttl_hours' => (int) env('DOWNLOADS_FILE_TTL_HOURS', 24),
    'daily_per_user' => (int) env('DOWNLOADS_DAILY_PER_USER', 20),
    'pending_timeout_seconds' => 900,
    'retry_failed_after_seconds' => 120,
    'max_chars' => 8_000_000,
    'max_pages' => 5000,
    'audit_retention_days' => 365,
    'pdf' => [
        'encrypt' => true,
        'compress' => true,
    ],
    'offline' => [
        'max_devices' => (int) env('OFFLINE_MAX_DEVICES', 3),
        'max_books_per_device' => (int) env('OFFLINE_MAX_BOOKS_PER_DEVICE', 50),
        'max_days' => (int) env('OFFLINE_MAX_DAYS', 30),
        'max_reads_per_sync' => 500,
    ],
];
