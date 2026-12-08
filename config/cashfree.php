<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Cashfree Payments Configuration (MalonStays Primary Gateway)
    |--------------------------------------------------------------------------
    |
    | Official Cashfree Payment Gateway & Easy Split API configuration.
    | Base URLs are strictly allowlisted and never user-configurable.
    | Live payment processing and Easy Split settlements remain disabled
    | by default until explicitly enabled in production.
    |
    */

    'enabled' => (bool) env('CASHFREE_ENABLED', false),

    'mode' => strtolower(trim((string) env('CASHFREE_MODE', 'sandbox'))),

    'live_enabled' => (bool) env('CASHFREE_LIVE_ENABLED', false),

    'client_id' => trim((string) env('CASHFREE_CLIENT_ID', '')),

    'client_secret' => trim((string) env('CASHFREE_CLIENT_SECRET', '')),

    'api_version' => trim((string) env('CASHFREE_API_VERSION', '2026-01-01')),

    'webhook_tolerance_seconds' => max(60, (int) env('CASHFREE_WEBHOOK_TOLERANCE_SECONDS', 300)),

    'webhook_max_retry_window_seconds' => max(300, (int) env('CASHFREE_WEBHOOK_MAX_RETRY_WINDOW_SECONDS', 86400)),

    'webhook_future_skew_seconds' => max(15, (int) env('CASHFREE_WEBHOOK_FUTURE_SKEW_SECONDS', 60)),

    'allow_destructive_rollback' => (bool) env('MALON_ALLOW_DESTRUCTIVE_CASHFREE_ROLLBACK', false),

    'endpoints' => [
        'sandbox' => 'https://sandbox.cashfree.com/pg',
        'production' => 'https://api.cashfree.com/pg',
    ],

    'easy_split' => [
        'enabled' => (bool) env('CASHFREE_EASY_SPLIT_ENABLED', false),
        'api_version' => trim((string) env('CASHFREE_EASY_SPLIT_API_VERSION', env('CASHFREE_API_VERSION', '2026-01-01'))),
        'schedule_option' => (int) env('CASHFREE_EASY_SPLIT_SCHEDULE_OPTION', 1),
        'min_split_delay_seconds' => max(0, (int) env('CASHFREE_EASY_SPLIT_MIN_DELAY_SECONDS', 120)),
        'max_split_window_days' => max(1, min(45, (int) env('CASHFREE_EASY_SPLIT_MAX_WINDOW_DAYS', 2))),
        'deferred_hold_enabled' => filter_var(env('CASHFREE_EASY_SPLIT_DEFERRED_HOLD_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'deferred_hold_max_days' => max(1, min(45, (int) env('CASHFREE_EASY_SPLIT_DEFERRED_HOLD_MAX_DAYS', 45))),
    ],
];
