<?php

return [

    'name' => env('APP_NAME', 'Nondon'),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'asset_url' => env('ASSET_URL'),

    'timezone' => 'Asia/Dhaka',

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
     * Money as the storefront sees it. Amounts are stored as decimal:2
     * strings everywhere; this only drives the glyph printed in front of
     * them on the POS/checkout surfaces (receipts keep their own layout).
     */
    'currency_symbol' => env('CURRENCY_SYMBOL', '৳'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            array_map('trim', explode(',', env('APP_PREVIOUS_KEYS', '')))
        ),
    ],

    'phpredis' => false,

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
