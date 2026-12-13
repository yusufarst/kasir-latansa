<?php

return [
    // Business time zone for business_date and display (BR-23); the app itself runs in UTC.
    'business_tz' => env('KASIR_BUSINESS_TZ', 'Asia/Jakarta'),

    // Feature flags from contracts/permissions.json (R7).
    'flags' => [
        'KASIR_DISCOUNT' => env('KASIR_DISCOUNT', 'on'),
        'KASIR_COSTING' => env('KASIR_COSTING', 'on'),
        'KASIR_OWNER_2FA' => env('KASIR_OWNER_2FA', 'on'),
    ],

    // Build SHA baked into the image; /version returns only this value.
    'version' => env('APP_VERSION', 'dev'),

    // Preview Codespace and CI only: DemoSeeder's synthetic sign-in password. Unset → generated per
    // run and printed (COMMON-STANDARD §12.6). DemoSeeder refuses production.
    'demo_password' => env('DEMO_PASSWORD'),
    'demo_pin' => env('DEMO_PIN'),

    // Preview Codespace only: its public https origin, written by .devcontainer/post-create.sh. Absolute
    // URLs use it instead of the forwarder's localhost (App\Http\Middleware\PreviewOrigin). Ignored in production.
    'preview_origin' => env('KASIR_PREVIEW_ORIGIN'),

    // Days of synthetic history ShowcaseSeeder simulates for the preview dataset (the main outlet gets all
    // of them, the second outlet up to the last 92). Tests set a short span; ShowcaseSeeder never runs in production.
    'showcase_days' => (int) env('KASIR_SHOWCASE_DAYS', 425),

    // Whole-transaction attempts on a deadlock or serialization failure (docs/03 §5, App\Support\Tx).
    'tx_attempts' => 3,

    // Seconds a photo upload waits for the processing lock before BUSY (FT-PHOTO-01).
    'photo_lock_wait' => 10,

    // Off-server bucket for app:backup-files (D-09). rclone reads the `offsite` remote from the
    // RCLONE_CONFIG_OFFSITE_* environment itself; only whether it is set is kept here, never a key.
    'files_bucket' => env('KASIR_FILES_BUCKET'),
    'offsite_configured' => filled(env('RCLONE_CONFIG_OFFSITE_TYPE')) && filled(env('RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID')) && filled(env('RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY')),
    'deleted_files_days' => 90,

    // Database identities and grants (docs/09 §2, §5). Role names are plain identifiers; tests that share
    // a PostgreSQL cluster give them unique suffixes because roles are cluster-wide.
    'db' => [
        'owner_role' => 'kasir_owner',
        'migrator_username' => 'kasir_migrator',
        'app_role' => 'kasir_app',
        'ops_role' => 'kasir_ops',
        'recovery_role' => 'kasir_recovery',

        // The only tables kasir_app may DELETE from (docs/09 §2.1): rows that are temporary by nature or
        // replaced by an edit. Every other table, business records first, is never deleted by the app.
        // Derived from the code: sessions (Sessions, the session driver), cache and cache_locks (database
        // cache, locks), jobs/job_batches/failed_jobs (queue), password_reset_tokens (password broker; the
        // table is absent today and skipped), idempotency_keys (expired keys), stock_count_lines (a draft
        // count's line removed by StockCount), product_barcodes (replaced by a product edit, ProductWriter),
        // user_outlets (assignments synced by the user forms). FT-DB-01 compares this list with the code.
        // A table named here that does not exist yet is skipped, so later slices can add theirs (cart and
        // receiving drafts) without touching the grants code.
        'app_delete_tables' => [
            'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
            'idempotency_keys', 'stock_count_lines', 'product_barcodes', 'user_outlets',
        ],

        // Sequences kasir_app may also setval (needs UPDATE; nextval only needs USAGE): kasir:numbering-floor
        // product-code raises product_code_seq from the app container.
        'app_sequence_update' => ['product_code_seq'],

        // Tables kasir_ops may INSERT and UPDATE (docs/09 §2): the ops worker's own bookkeeping. The grants
        // also give it USAGE on the sequences those tables own (computed from this list, never hard-coded).
        // recovery_requests is the recovery worker's request log (docs/09 §9); a name whose table does not
        // exist yet is skipped.
        'ops_write_tables' => ['backup_runs', 'recovery_requests', 'ops_events', 'ops_status'],

        // kasir:migrate refuses unless a verified backup is at most this many minutes old (docs/09 §5).
        'migration_backup_max_minutes' => 60,
    ],
];
