<?php

/*
 * Backup and recovery settings (docs/09). Paths are the container mounts of docs/09 §3; the ops
 * worker writes backups_path, the web app only reads it.
 */
return [
    // Encrypted packages and their temporary files (`.tmp/`). A blank variable (.env.example) means the default.
    'backups_path' => env('KASIR_BACKUPS_PATH') ?: storage_path('app/backups'),

    // Packages uploaded from a drive, waiting for validation (docs/09 §9 step 1).
    'incoming_path' => env('KASIR_INCOMING_PATH') ?: storage_path('app/incoming'),

    // The issuance register `issuance.log` (docs/09 §8), outside the database and the files volume.
    'ledger_path' => env('KASIR_LEDGER_PATH') ?: storage_path('app/ledger'),

    // `recovery.json`: the maintenance switch and recovery progress (docs/09 §9 step 6).
    'control_path' => env('KASIR_CONTROL_PATH') ?: storage_path('app/control'),

    // `ops.lock`, shared with Latansa Jogja's ops worker so that no two backups or restores overlap.
    'shared_lock_path' => env('KASIR_SHARED_LOCK_PATH') ?: storage_path('app/locks'),

    // Product photos and other stored files that go into every package.
    'files_path' => storage_path('app/private'),

    // Directory holding pg_dump, pg_restore and psql; empty = found on PATH (the release image).
    'pg_bin' => env('KASIR_PG_BIN') ?: '',

    // Daily backup time in the business time zone (kasir.business_tz).
    'daily_at' => '02:00',

    // How long a run waits for ops.lock before it fails with LOCK_TIMEOUT, and how often it retries.
    'lock_wait_seconds' => 1800,
    'lock_poll_seconds' => 5,

    // A backup needs 2 x the last package size plus this much free space (docs/09 §6.3 step 2).
    'min_free_bytes' => 1073741824,

    // pg_dump and pg_restore are stopped after this long.
    'process_timeout' => 7200,

    // Retention (docs/09 §6.4): newest daily package of each of the last N dates, ISO weeks and
    // months that have one; other kinds are kept for other_days.
    'retention' => [
        'daily' => 7,
        'weekly' => 4,
        'monthly' => 12,
        'other_days' => 30,
    ],

    // The ops worker's loop (docs/09 §3, §6.4).
    'worker' => [
        'tick_seconds' => 5,
        'heartbeat_seconds' => 60,
        'daily_retry_minutes' => 30,
        'daily_max_attempts' => 3,
        // A RUNNING run older than this whose worker is gone is failed so the day can be retried.
        'orphan_after_seconds' => 120,
    ],

    // Warning thresholds shown on Backup & Pemulihan (docs/09 §6.4).
    'warn' => [
        'backup_overdue_hours' => 26,
        'external_overdue_days' => 7,
        'disk_high_percent' => 80,
        'worker_stale_seconds' => 300,
    ],

    // Connection of the ops worker (config/database.php `ops`).
    'ops_connection' => 'ops',

    // Chunked package upload from a drive (docs/09 §9 step 1, BKP-UPLOAD). Chunks stay well under the
    // 12 MB request limit of docs/07; they arrive in order so the server hashes as they come.
    'upload' => [
        'max_bytes' => 20 * 1024 * 1024 * 1024,
        'chunk_bytes' => 4 * 1024 * 1024,
        'ttl_hours' => 24,
    ],

    // Recovery (docs/09 §9, §9.1).
    'recovery' => [
        // Connection of kasir_recovery to the maintenance database: it creates and renames databases.
        'connection' => 'recovery',
        // A request waits this long for the Owner's confirmation before it expires.
        'request_ttl_minutes' => 30,
        // Free disk needed on the files volume: this many times the decrypted size (docs/09 §9 step 5).
        'disk_factor' => 2.5,
        // A decrypted package may not be larger than this (guards the extraction).
        'max_plain_bytes' => 64 * 1024 * 1024 * 1024,
        // How long the finished state stays on the public progress page.
        'status_keep_minutes' => 60,
        // The switch retries ending the live sessions this many times before it gives up (and undoes itself).
        'switch_attempts' => 5,
        // How long the recovery waits for the transactions in flight before it gives up with DRAIN_TIMEOUT
        // (docs/09 §9 step 6a). Below the database's statement_timeout (30 s), which bounds the wait too.
        'drain_seconds' => 20,
        // An undo after a failed switch retries its renames this many times before it keeps maintenance on.
        'undo_attempts' => 3,
    ],
];
