<?php

return [

    'summaries' => [
        'enabled' => (bool) env('AI_SUMMARIES_ENABLED', false),
        'provider' => env('AI_SUMMARIES_PROVIDER', 'null'),
        'free_scope' => env('AI_SUMMARIES_FREE_SCOPE', 'catalog'),
        'model' => env('AI_SUMMARIES_MODEL', 'claude-haiku-5-5'),
        'effort' => env('AI_SUMMARIES_EFFORT', 'low'),
        'max_output_tokens' => (int) env('AI_SUMMARIES_MAX_OUTPUT_TOKENS', 2048),
        'chunk_chars' => (int) env('AI_SUMMARIES_CHUNK_CHARS', 200000),
        'recap_anchor_every' => (int) env('AI_SUMMARIES_RECAP_ANCHOR_EVERY', 10),
        'paid_daily_tokens' => (int) env('AI_SUMMARIES_PAID_DAILY_TOKENS', 0),
        'cooldown_seconds' => (int) env('AI_SUMMARIES_COOLDOWN_SECONDS', 600),
        'daily_requests_per_user' => (int) env('AI_SUMMARIES_DAILY_PER_USER', 60),
        'pending_timeout_seconds' => 600,
        'retry_failed_after_seconds' => 120,
    ],

    'providers' => [
        'anthropic' => [
            'key' => env('ANTHROPIC_API_KEY'),
        ],
        'gemini' => [
            'key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
            'thinking_level' => env('GEMINI_THINKING_LEVEL'),
        ],
    ],

];
