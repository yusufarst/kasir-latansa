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

    // Whole-transaction attempts on a deadlock or serialization failure (docs/03 §5, App\Support\Tx).
    'tx_attempts' => 3,

    // Seconds a photo upload waits for the processing lock before BUSY (FT-PHOTO-01).
    'photo_lock_wait' => 10,

    // Off-server bucket for app:backup-files (D-09). rclone reads the `offsite` remote from the
    // RCLONE_CONFIG_OFFSITE_* environment itself; only whether it is set is kept here, never a key.
    'files_bucket' => env('KASIR_FILES_BUCKET'),
    'offsite_configured' => filled(env('RCLONE_CONFIG_OFFSITE_TYPE')) && filled(env('RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID')) && filled(env('RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY')),
    'deleted_files_days' => 90,
];
