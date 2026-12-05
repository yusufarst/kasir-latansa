<?php

return [
    // Business time zone for business_date and display (BR-23); the app itself runs in UTC.
    'business_tz' => env('KASIR_BUSINESS_TZ', 'Asia/Jakarta'),

    // Feature flags from contracts/permissions.json (R7).
    'flags' => [
        'KASIR_DISCOUNT' => env('KASIR_DISCOUNT', 'on'),
        'KASIR_COSTING' => env('KASIR_COSTING', 'on'),
    ],

    // Build SHA baked into the image; /version returns only this value.
    'version' => env('APP_VERSION', 'dev'),

    // Preview Codespace and CI only: DemoSeeder's synthetic sign-in password. Unset → generated per
    // run and printed (COMMON-STANDARD §12.6). DemoSeeder refuses production.
    'demo_password' => env('DEMO_PASSWORD'),
    'demo_pin' => env('DEMO_PIN'),

    // Off-server bucket for app:backup-files (D-09).
    'files_bucket' => env('KASIR_FILES_BUCKET'),
];
