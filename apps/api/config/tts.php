<?php

/*
|--------------------------------------------------------------------------
| Narración IA (Text-to-Speech) — control de costos y proveedor
|--------------------------------------------------------------------------
| ARQUITECTURA PREPARADA, NO ACTIVA. Mientras `enabled` sea false y `provider`
| sea 'null', la narración IA NO genera nada (App\Services\Tts\AiNarration::
| operational() es false). Conectar un proveedor real requiere decisiones de
| producto/costos/derechos pendientes (ver docs/AI_NARRATION_ARCHITECTURE.md).
|
| Nada de esto se expone al cliente: claves y precios viven aquí (entorno).
*/

return [

    // Interruptor operativo. Por sí solo NO reactiva nada: además hace falta un
    // proveedor real enlazado (fail-closed en AiNarration::operational()).
    'enabled' => env('TTS_ENABLED', false),

    // Proveedor activo: null | openai | elevenlabs | google | azure | polly.
    // Solo 'null' está implementado hoy.
    'provider' => env('TTS_PROVIDER', 'null'),

    // Credenciales por proveedor (vacías por defecto; nunca hardcodear).
    'providers' => [
        'openai' => [
            'key' => env('TTS_OPENAI_KEY'),
            'model' => env('TTS_OPENAI_MODEL', 'gpt-4o-mini-tts'),
            'usd_per_1k_chars' => env('TTS_OPENAI_USD_PER_1K', 0.015),
        ],
        'elevenlabs' => [
            'key' => env('TTS_ELEVENLABS_KEY'),
            'usd_per_1k_chars' => env('TTS_ELEVENLABS_USD_PER_1K', 0.30),
        ],
    ],

    // Almacenamiento del audio (objetos, NUNCA blobs en BD). Disco privado.
    'storage_disk' => env('TTS_STORAGE_DISK', 'local'),
    'audio_format' => env('TTS_AUDIO_FORMAT', 'mp3'),
    // URLs firmadas de reproducción: minutos de validez.
    'signed_url_ttl_minutes' => env('TTS_SIGNED_URL_TTL', 60),

    // ── Control de costos (todo configurable; valores conservadores) ──
    'quotas' => [
        // Caracteres incluidos por mes según plan (0 = sin acceso).
        'monthly_chars' => [
            'free' => 0,
            'premium' => 0,
            'premium_plus' => (int) env('TTS_QUOTA_PLUS_CHARS', 500_000),
        ],
        // Tope por libro y por capítulo (evita generar una obra gigante de golpe).
        'max_chars_per_chapter' => (int) env('TTS_MAX_CHARS_PER_CHAPTER', 60_000),
        'max_chars_per_request' => (int) env('TTS_MAX_CHARS_PER_REQUEST', 4_000),
    ],

    'limits' => [
        // Generaciones simultáneas por usuario y globales (colas).
        'concurrent_per_user' => (int) env('TTS_CONCURRENT_PER_USER', 1),
        'concurrent_global' => (int) env('TTS_CONCURRENT_GLOBAL', 20),
        // Rate limit de solicitudes de generación por usuario.
        'requests_per_minute' => (int) env('TTS_REQUESTS_PER_MINUTE', 10),
    ],

    // Presupuesto máximo (circuit breaker). Al superarse, se deja de generar.
    'budget' => [
        'per_user_usd_monthly' => (float) env('TTS_BUDGET_USER_USD', 2.0),
        'global_usd_daily' => (float) env('TTS_BUDGET_GLOBAL_DAILY_USD', 50.0),
        // Si el proveedor falla N veces seguidas, abrir el breaker este tiempo.
        'circuit_breaker_failures' => (int) env('TTS_BREAKER_FAILURES', 5),
        'circuit_breaker_cooldown_seconds' => (int) env('TTS_BREAKER_COOLDOWN', 300),
    ],

    // Deduplicación: TTL del audio cacheado por hash (0 = sin expiración).
    'dedupe_cache_days' => (int) env('TTS_DEDUPE_DAYS', 0),
];
