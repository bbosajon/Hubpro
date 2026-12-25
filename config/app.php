<?php

return [

    'name' => env('APP_NAME', '6valley'),

    'mode' => env('APP_MODE', 'live'),

    'guest_id_legacy_until' => env('GUEST_ID_LEGACY_UNTIL', '2027-01-31'),

    'response_compression' => env('APP_RESPONSE_COMPRESSION', true),

    'theme' => env('WEB_THEME') ?: 'default',

    'force_https' => env('FORCE_HTTPS', false),

    'development_environment' => env('DEVELOPMENT_ENVIRONMENT', false),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'lazy_loading_guard' => env('LAZY_LOADING_GUARD', env('APP_ENV') === 'local' ? 'log' : 'off'),

    'url' => env('APP_URL', 'http://localhost'),

    'host_domain' => env('APP_HOST_DOMAIN'),

    'host_base_domain' => env('APP_HOST_BASE_DOMAIN'),

    'timezone' => 'Asia/Dhaka',

    'schedule_timezone' => 'Asia/Dhaka',

    'multi_node' => (bool) env('APP_MULTI_NODE', false),

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    'payment_redirect_schemes' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENT_REDIRECT_SCHEMES', ''))))),

    'payment_redirect_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENT_REDIRECT_HOSTS', ''))))),

    'playwright_base_url' => env('PLAYWRIGHT_BASE_URL'),

];
