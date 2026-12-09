# 09 — Production data protection, backup and recovery

The single home for how Kasir Latansa protects production data: who can reach the database, which operations are refused, how backups are made, encrypted, copied to external storage and restored, and how document numbers survive a restore. Owner directive "Permanent production data protection, external backup, safe recovery and autonomous CI/CD" (2026-12-05). The shared rules are in [COMMON-STANDARD §12.10](../COMMON-STANDARD.md#1210-production-data-protection); deployment steps are in [07](07-DEPLOYMENT.md). **This slice must pass before the first production release.**

## 1. Rules that never change

1. **No agent touches live data.** Coding agents never receive production database credentials and never query, browse, clone, migrate, correct or restore the production database. This covers Claude Code, Codex, Antigravity, Jules, subagents and every future automated tool. Only the running application, through its own authorized operations, reads and writes business data.
2. **Production is never reset.** On a populated database the following are refused by permissions, by code and by procedure (§4):
   - `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`;
   - `db:seed`, `DemoSeeder` and any synthetic data;
   - `DROP DATABASE`, `DROP SCHEMA`, `TRUNCATE`, unapproved `DROP TABLE` or `DROP COLUMN`, and mass `DELETE` or `UPDATE`;
   - restoring over the active database;
   - removing database, files, backup or ledger volumes, `docker compose down -v`, `docker volume prune`, `docker system prune` with volumes, and global or unrelated cleanup.

   A destructive command is never a workaround for a failed migration or deployment.
3. **Development and tests use disposable synthetic databases only:** Cloud sessions, GitHub Actions and the preview Codespace. Real records are never copied into them or into an AI service. No permanent staging is needed. Docker Desktop is never used on the owner's laptop.
4. **A restore never overwrites the live database first.** It goes into a new database, is validated, and replaces the live one only by a controlled switch that keeps the previous database (§9).
5. **A document number is never issued twice**, even after a restore (§8).
6. **Nothing is called verified without a check.** A finished download is not a verified backup; a written file is verified only when its SHA-256 matches; external storage is confirmed only by the owner (§7).

## 2. Database identities

| Identity | Login | Rights | Where its credentials live |
|---|---|---|---|
| `kasir_owner` | No (`NOLOGIN`) | Owns the schema, tables, sequences and functions | Nowhere: nobody logs in as it |
| `kasir_migrator` | Yes | Member of `kasir_owner`; used only by `kasir:migrate` (§5) | The owner's password manager. Typed when a migration is authorized; never in a container, Coolify variable, GitHub or a chat |
| `kasir_app` | Yes | `CONNECT`; schema `USAGE`; `SELECT, INSERT, UPDATE` on tables; `DELETE` only on the working tables of §2.1; sequence `USAGE, SELECT`; no `TRUNCATE`, `REFERENCES`, `TRIGGER`, `CREATE`; not the owner; no superuser, `CREATEDB` or `CREATEROLE` | The web application's Coolify variables |
| `kasir_ops` | Yes | `pg_read_all_data`; `INSERT, UPDATE` on `backup_runs`, `recovery_requests`, `ops_events`, `ops_status` only, with `USAGE` on their sequences | The ops worker's Coolify variables |
| `kasir_recovery` | Yes | `CREATEDB`; member of `kasir_owner`; `pg_signal_backend`; owner of the `kasir` database object (not its tables) so it can rename it | The ops worker's Coolify variables. The worker runs only the fixed steps of §9 |
| Coolify's database superuser | Yes | Created by Coolify | Coolify only. Used once by the operator to create the roles above with the SQL printed by `php artisan kasir:db-roles-sql` ([07 §3](07-DEPLOYMENT.md#3-one-time-setup)) |
| CI and Cloud databases | Disposable | Anything | Generated per run; synthetic data |

### 2.1 Delete rights
`kasir_app` may delete only from working tables whose rows are temporary by nature: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`, `idempotency_keys` (expired), cart drafts, receiving drafts, count lines of a draft count, product barcodes and product photos replaced by an edit, and user outlet assignments. The exact list is `config('kasir.db.app_delete_tables')`, applied by `kasir:db-roles-sql` and after every migration by `kasir:migrate`; FT-DB-01 checks it against the code. Business records (sales, payments, returns, shifts, cash movements, stock documents and lines, stock ledger, balances, document sequences, audit, users, outlets, products) are never deleted by the app; their corrections are new records.

### 2.2 Network and secrets
- The PostgreSQL resource has public access off and sits only on the app's Coolify network.
- Credentials are set as Coolify variables of the container that needs them, never in the repository, the image, GitHub, prompts or logs.
- `kasir_migrator`'s password is held only by the owner.
- The Hostinger and Coolify connectors and terminals are not a bypass: a coding session uses only read-only operations and never opens a database console. Server changes follow [07 §12](07-DEPLOYMENT.md#12-hostinger-agent-prompt-copy-ready) with owner approval.

## 3. Containers

The same release image runs as two Coolify applications on the app's network. Both pin the image by digest in the release pull request.

| Application | Command | Database role | Mounts |
|---|---|---|---|
| `kasir-latansa` (web) | NGINX and PHP-FPM; healthy on `/up` | `kasir_app` | files (rw), backups (**ro**, to stream encrypted packages), incoming (rw, uploaded packages), ledger (rw, append), control (ro) |
| `kasir-latansa-ops` (worker) | `php artisan kasir:ops`, no domain, no port | `kasir_ops`, `kasir_recovery` | files (rw), backups (rw), incoming (rw), ledger (ro), control (rw), shared lock (rw) |

Host paths, outside Docker volumes so that no deploy or volume cleanup removes them:

| Mount | Host path | Contents |
|---|---|---|
| backups | `/srv/latansa/kasir/backups` | Encrypted packages and the retention index |
| incoming | `/srv/latansa/kasir/incoming` | Uploaded packages awaiting validation; emptied after 24 hours |
| ledger | `/srv/latansa/kasir/ledger` | The issuance register (§8) |
| control | `/srv/latansa/kasir/control` | `recovery.json`: maintenance switch and progress during a recovery (§9.2). `recovery-seal.json`: the worker's public sealing key and heartbeat |
| shared lock | `/srv/latansa/shared/locks` | `ops.lock`, shared with Latansa Jogja's ops worker |

The files volume stays the named Docker volume of [COMMON-STANDARD §12.3](../COMMON-STANDARD.md#123-production-layout-per-app-on-the-existing-coolify).

The web container never holds backup or recovery credentials. The worker never serves HTTP. Neither has a shell endpoint or accepts SQL.

## 4. Destructive operation guards

| Layer | Guard |
|---|---|
| Permissions | `kasir_app` cannot drop, truncate, alter or own anything (§2). `migrate:fresh` and friends fail with a permission error even if invoked. |
| Database identity | `system_identity` (one row): `app = kasir-latansa`, `instance_id` (UUID), `environment` = `production` or `disposable`, set by `kasir:install` from `APP_ENV` and never changed by the app. |
| Code | `DB::prohibitDestructiveCommands()` is on when `APP_ENV=production` **or** the connected database says `production`. `db:seed` and `DemoSeeder` refuse a database that says `production` or has any sale, whatever `APP_ENV` says. `migrate` refuses unless run through `kasir:migrate` with the migrator role on a production database. |
| Start-up | The image never migrates on start (`AUTORUN_LARAVEL_MIGRATION=false`); it only builds caches. |
| CI | The migration guard (§5.1) fails a pull request that adds a destructive migration. |
| Procedure | The operator rules of [COMMON-STANDARD §12.7](../COMMON-STANDARD.md#127-server-operations-and-the-hostinger-agent) and [07 §12](07-DEPLOYMENT.md#12-hostinger-agent-prompt-copy-ready). |

## 5. Schema changes

1. The migration is written in code, additive and backward compatible: new tables, new nullable or defaulted columns, new indexes created concurrently where large. The previous image must keep working on the new schema.
2. CI runs it on a disposable database from empty, and from the previous release's schema with synthetic data, then checks that the data is preserved (`kasir:integrity`, row counts).
3. The pull request documents the change, its risk and its forward-recovery step. Migrations are never reversed in production; a defect is fixed by a new migration.
4. The release pull request flags it ("Migrasi: ya") and lists the pending migration names and their hash.
5. The owner authorizes the migration explicitly, separately from an ordinary release.
6. The ops worker makes a verified pre-migration backup (§6): **Buat backup sekarang**, status VERIFIED.
7. The release pull request is merged. Both applications redeploy: the worker comes up on the new image at once (its health check does not depend on the schema); the new web container stays unhealthy (`/up` 503, step 9) and the previous one keeps serving.
8. Within 60 minutes of the backup, the operator runs `php artisan kasir:migrate` as a one-off command in the terminal of the **new** worker container (a container of the new image), checks that the printed hash equals the one on the release pull request, runs it again with `--expect=<hash>`, and the owner types the migrator password when asked. The command:
   - connects as `kasir_migrator` and runs as `kasir_owner`;
   - refuses unless the pending migrations hash to `<hash>`;
   - refuses unless a verified backup newer than 60 minutes exists;
   - refuses a destructive migration (§5.1);
   - holds the shared `ops.lock` (§6.3), so no backup or recovery runs at the same time;
   - runs the migrations with a lock and records `schema.migrated` in the audit log.
9. The web application becomes healthy. `/up` answers 503 while the image has migrations the database lacks, so the new web container never takes traffic before the migration; if its deployment gave up waiting, the operator redeploys the web application in Coolify. The expand-only rule of step 1 keeps the previous container working on the migrated schema in between.

A release that needs an unapproved migration is blocked and reported.

### 5.1 Destructive migration guard
`tests/Feature/MigrationGuardTest.php` and `kasir:migrate` scan migration files. They refuse `drop`, `dropIfExists`, `dropColumn`, `renameColumn`, `rename`, `truncate`, `DROP`, `TRUNCATE`, `ALTER … TYPE` and `DELETE FROM` in an `up()` method. No destructive migration is authorized at present.

## 6. Backups

### 6.1 Package
One file per backup: `kasir-latansa_<instance8>_<YYYYMMDD-HHmmss>_<kind>.klb`.

| Part | Contents |
|---|---|
| Plain header | Magic `KLB1`, then a length-prefixed JSON header: format version, app identity, `instance_id`, `key_id`, creation time (UTC), kind, app version, schema version (last migration), PostgreSQL server version, the sealed file key and the secretstream header. No business data. |
| Encrypted body | A tar stream with an allowlist of names:<ul><li>`manifest.json`, repeating the header fields with sizes, counts and the SHA-256 of every member;</li><li>`db.dump`: `pg_dump -Fc` of the application database, made as `kasir_ops` in one repeatable-read snapshot;</li><li>`files/…`: the files volume, product photos and any other stored files;</li><li>`ledger/issuance.log`: the issuance register (§8).</li></ul> |

Settings, numbering counters, audit and the restore guard state live in the database dump. Application secrets (`APP_KEY` and the database passwords) are **not** in the package; they are kept by the owner (§10).

**Media consistency.** Stored files are never changed in place: a new photo gets a new name and the old file is pruned only after it is out of every backup, so files copied after the database snapshot are a superset of what the snapshot references.

### 6.2 Encryption
Libsodium is built into PHP; no custom cryptography.
- **Backup key.** The owner sets it once in Backup & Pemulihan. The app generates a recovery code of 120 random bits, shown as `XXXX-XXXX-XXXX-XXXX-XXXX-XXXX` in base32, together with:
  - an instruction to write it on paper and keep it away from the server;
  - a warning that **without this code no backup can be opened, by anyone**;
  - a check that the owner retyped three groups of it.

  Argon2id (`sodium_crypto_pwhash`, moderate limits, random salt) turns the code into a seed for an X25519 key pair. The server stores only:
  - the public key;
  - the salt;
  - the limits;
  - `key_id`, the first 8 bytes of the public key's BLAKE2b hash.

  The code and the secret key are never stored or logged.
- **Each file:**
  - a random 32-byte file key, sealed to the public key with `crypto_box_seal`;
  - the body encrypted with `crypto_secretstream_xchacha20poly1305` in 1 MiB chunks, the last one tagged `FINAL`;
  - the header's SHA-256 bound as additional data to every chunk.

  This means the server can make backups without the code, a truncated or altered file is rejected, and a header from one package cannot be combined with another package's body.
- **Changing the key** creates a new key pair. Older packages still need the older code; the page lists which key each package uses.

### 6.3 Making a backup
The worker:
1. Takes the shared lock `ops.lock`, waiting up to 30 minutes, so that Kasir and Latansa Jogja never back up or restore at the same time.
2. Checks free disk: at least 2 × the last package size + 1 GB, else it fails with `DISK_LOW`.
3. Runs `pg_dump -Fc` into the private temporary folder `backups/.tmp` (mode 0700, on the server disk that already holds the database), because a tar member needs its size up front; then streams dump, files and register → tar → encryption → a temporary package in the same folder, with no full copy in memory. Every exit path removes the temporary files, and the next run clears anything a killed worker left.
4. Verifies what it can without the owner's code (the server holds only the public key):
   - before encryption, `pg_restore --file=/dev/null` reads the whole dump: the table of contents and every data block;
   - after writing, the file is read back from disk and its SHA-256 must equal the hash computed while writing, so the stored bytes are exactly the bytes produced.
5. Records the package SHA-256 and size, renames the file to its final name and marks the run `VERIFIED`.

Decryption and every member checksum are checked whenever the owner's code is given: in **Uji pemulihan**, the in-app restore drill (§9.1), and at every recovery.

Any failure leaves the run `FAILED` with a reason and deletes the temporary file. A temporary file is never listed as a backup.

### 6.4 Schedule and retention
- **When backups are made:**
  - daily at 02:00 WIB (`kind=daily`);
  - before an authorized migration (`pre-migration`);
  - before a recovery (`pre-recovery`);
  - on demand by the Owner (`manual`).
- **Retention:**
  - 7 daily, 4 weekly (Sunday) and 12 monthly (the first day of the month);
  - manual, pre-migration and pre-recovery packages for 30 days.
- **Never deleted:**
  - the newest `VERIFIED` package;
  - any package if deleting it would leave none `VERIFIED`.
- **Warnings** appear on Backup & Pemulihan and in the Owner's Beranda attention list:
  - disk above 80 %;
  - a failed backup;
  - no successful backup in 26 hours;
  - no external copy in 7 days.

### 6.5 Where the copies are (3-2-1 without spending)
1. The live database.
2. Encrypted packages on the server's host path, which no deploy removes. They are still on the same server, which is **not enough on its own**.
3. The owner's external drive (USB, SSD or HDD), through §7, at least weekly. This is the off-site and offline copy.

Hostinger's weekly VPS backup is an extra whole-server copy outside the app's control; it is not counted as the recovery path. A free-tier cloud copy (D-09) can be added later without changing the package. The app does not claim 3-2-1 until an external copy has been confirmed within the last 7 days.

## 7. External backup from the browser

The browser cannot reach a drive by itself. The owner chooses the location every time.

1. **Generate:** the Owner taps **Buat backup sekarang**; the worker makes and verifies the package (§6.3) while the page shows the progress.
2. **Transfer:**
   - **Chrome and Edge on a computer (File System Access API):** **Simpan ke drive eksternal** opens the system save dialog (`showSaveFilePicker`) for the drive the owner picks. The package is fetched from a signed link valid for 10 minutes, Owner session only, and streamed to the file without holding it in memory.
   - **Other browsers:** **Unduh berkas** downloads the package. The page explains that the file must then be moved to the external drive by hand.
3. **Verify the file:** after a File System Access save, the page reads the written file back and computes its SHA-256 in the browser. A match records `FILE_VERIFIED`; a mismatch, cancel, disconnect, full disk or interruption records `TRANSFER_FAILED`, offers a retry, and the partial file is never called valid. After a plain download, **Periksa berkas di drive** lets the owner pick the file from the drive to compute the same check.
4. **Confirm the external copy:** the browser cannot tell whether a location is an external drive. The owner ticks **Berkas ini tersimpan di drive eksternal** and optionally names the drive. That records `EXTERNAL_CONFIRMED` with the time and the Owner.

Each stage is shown separately in the history. The page never says "tersimpan di USB" on its own authority.

## 8. Issuance register and numbering after a restore

- **Register:** every time a document number or product code is allocated, the web app appends `{type, outlet, business_date, number, at}` to `ledger/issuance.log`, inside the business transaction before it commits. It takes an exclusive file lock and calls `fsync`.
- **What a rollback does:** a rolled-back transaction leaves a recorded number unused. That can only raise the floor after a restore, which leaves a gap; it never causes reuse.
- **If the append fails:** the transaction fails with `BUSY`. A number is never issued that the register does not hold.
- **Where the register lives:** outside the database, so a restore does not roll it back. It is also copied into every package.
- **Floors after a restore,** for each `(outlet, type, business_date)` counter and for `product_code_seq`, the new floor is the highest of:
  - the restored counter;
  - the live database's counter, when the live database is still readable;
  - the register's highest number.

  Counters are only ever raised.
- **Known limit (VS12):** the register's counters for an outlet the restored database does not hold cannot be applied (the outlet id sequence is raised past them, so the id is never reused). If the operator re-creates such an outlet with the same code and issues documents on the same business date, the new outlet's numbers can repeat ones printed before the restore. After a restore, compare the outlet list with the last printed documents before re-creating an outlet.
- **When reconciliation is unreliable:** if the register is missing, unreadable or does not cover the restored database, the restored database is marked `numbering_blocked`, even when the live database could be read (VS12 chose the stricter rule: the register is the only source that also covers numbers issued after the live counters were read). Checkout, returns and stock documents then refuse with `NUMBERING_BLOCKED` until the operator raises the floors from the last paper numbers with `kasir:numbering-floor` and runs `kasir:numbering-floor --unblock`. Ranges are never guessed. `--unblock` first appends every counter the register does not cover, then clears the block and audits `numbering.unblocked`; a floor raised by hand is appended to the register in the same way.

## 9. Recovery

Only the Owner, through Pengaturan → Backup & Pemulihan; never automatic, never on deploy failure.

1. **Choose a package:** one on the server, or one uploaded from a drive (chunked upload into `incoming/`, size limit 20 GB).
2. **Validate** (worker):
   - magic and format version;
   - app identity and `instance_id`. A package of another app is refused; another instance is refused unless the target has no sales (disaster recovery onto a fresh install, §10);
   - `key_id`;
   - the recovery code, typed by the Owner and turned into the secret key in the web process, then sealed to the worker's own public key for this one request; the worker deletes it after use;
   - full decryption with every chunk authenticated;
   - every member checksum;
   - the archive allowlist: no absolute paths, no `..`, no links, sizes as in the manifest;
   - the schema version: equal to or older than this release. A newer one is refused.
3. **Show** the package time, size, counts (products, sales, documents) and the last number per outlet. Also show what will be lost: sales, documents and changes recorded after that time, counted on the live database. The package time has one-second resolution, so a record made in the same second counts as lost (`>=`): the count may be one too high, never too low.
4. **Confirm:** the Owner's password is required again (`password.confirm`, within 5 minutes), then the word `PULIHKAN` typed exactly.
5. **Capacity:** free disk must be at least 2.5 × the decrypted size, else `DISK_LOW` and nothing changes.
6. **Maintenance:** the worker writes `control/recovery.json`. The web app then answers every request except the recovery progress page with the maintenance page "Sedang memulihkan data".
7. **Pre-recovery backup** of the live database and files (§6.3), verified.
8. **Restore into isolation:**
   - `createdb kasir_r_<timestamp>`, owned by `kasir_owner`;
   - `pg_restore --exit-on-error --no-owner --role=kasir_owner` into it;
   - older-schema packages are then migrated forward with this release's migrations;
   - files extracted into `files/.restore-<timestamp>/`.
9. **Validate the restored copy:**
   - `kasir:integrity` against the temporary database and folder: ledger and balances, costing snapshots, document references, shift reconciliation and photo references;
   - `system_identity`;
   - grants for `kasir_app`.
10. **Reconcile numbering** (§8) in the temporary database.
11. **Switch over:**
    - end `kasir_app` sessions;
    - `ALTER DATABASE kasir RENAME TO kasir_prev_<timestamp>`, then `ALTER DATABASE kasir_r_<timestamp> RENAME TO kasir`. If the second rename fails, the first is undone at once;
    - files: move the live set to `files/.prev-<timestamp>/` and the restored set into place.
12. **Verify:**
    - the web app connects as `kasir_app`;
    - `kasir:integrity` passes;
    - `/up` answers.

    Then the maintenance switch is removed and `recovery.completed` is audited.
13. **On failure before step 11:** the temporary database and folder are removed and the live data was never touched. **During or after step 11** (a failed switch, a failed files swap or a failed verification): every move is undone, files first and then the two renames. In both cases the run ends `FAILED` with the reason, and the maintenance switch is removed only when the live database is verified: it answers and still carries its own `system_identity`. When that cannot be shown (a rename that cannot be undone, a live database that does not answer) maintenance stays on with the state `attention` and a message for the operator; nothing is guessed (§9.2).

The previous database and files are kept: `kasir_prev_<timestamp>` and `files/.prev-<timestamp>/`. They are listed on the page; removing them is an operator task after the owner's approval, not an app action. One recovery or backup runs at a time (`ops.lock` and a database advisory lock). Every step has a timeout and is recorded in `recovery_requests` and `ops_events`.

### 9.2 How the worker does it (VS12)

- **Recovery code.** The web process turns the typed code into the 64-byte package key pair with the KDF parameters of the package header (bounded: ops 1..8, memory 8192 KiB up to the moderate limit), checks that the `key_id` matches, seals the pair with `crypto_box_seal` to the worker's public key and stores only the sealed bytes in `recovery_requests.sealed_key`. The worker holds its key pair in memory only and publishes the public half in `control/recovery-seal.json`; a seal file older than `backup.warn.worker_stale_seconds` makes the request fail with `OPS_UNAVAILABLE`. The code is never stored, logged, audited, flashed to the session or put in Inertia props (`dontFlash(['code'])`). The sealed key is cleared when the run starts, on cancel and on expiry.
- **States.** `QUEUED`, `VALIDATING`, `VALIDATED` (waits up to 30 minutes for the Owner), `CONFIRMED`, `RUNNING`, `COMPLETED`, `FAILED`, `CANCELLED`, `EXPIRED` (the worker expires an unconfirmed request; requests still active inside a restored database are expired there, since their keys are dead). One active request at a time (unique index) and never beside a backup: `BACKUP_RUNNING`.
- **Maintenance switch.** `control/recovery.json` is written atomically and carries the state and step. The `RecoveryMaintenance` middleware runs first on every request, needs neither database nor session, and fails closed: an unreadable file means maintenance. `/up` still answers 200 (text) so the platform does not restart the container. The public page `/pemulihan` shows the generic progress only and, after a finished state, sends the browser back to `/` (3 seconds; 20 seconds for a warning or a failure).
- **Database steps** run as `kasir_recovery` through the `recovery` connection to the maintenance database `postgres` (`RECOVERY_DB_USERNAME`, `RECOVERY_DB_PASSWORD`; without them the default login is used, for development and CI): `CREATE DATABASE`, `ALTER DATABASE ... RENAME`, `ALLOW_CONNECTIONS`, `pg_terminate_backend` and `DROP DATABASE ... WITH (FORCE)` for the temporary names only. `pg_restore` runs with `--no-owner --role=kasir_owner`. Before the renames the switch closes connections to both databases and ends their sessions (up to `switch_attempts`).
- **Bookkeeping.** The restored database does not know the backups made since its package, nor the pre-recovery backup. Their rows (`backup_runs`, `backup_keys`, `backup_transfers`) are carried over from the previous database after the switch, so no package file is orphaned and the page keeps its history. A failure there is recorded in `ops_events` and does not fail the recovery. The audit entries of a recovery are written through the recovery role, as the database owner, into the database that is live at that moment (`kasir_ops` has no right on `audit_logs`); the previous database keeps its own audit trail.
- **Upload.** `BKP-UPLOAD` stores a package from a drive in `incoming/` in sequential chunks (4 MiB; `backup_uploads` tracks the progress). The server hashes with an incremental SHA-256 context and compares it with the browser's SHA-256 at completion, then reads the plain header. An upload expires after 24 hours; the worker removes expired files that no active request uses. An interrupted upload resumes from the chunk the server already holds.
- **Drill.** A drill runs steps 1–3 and 8–10 only; the live database, the live files and the maintenance switch are untouched, and its temporary database and folder are removed whatever the outcome.

### 9.1 Restore drill (Uji pemulihan)
The same steps 1–3 and 8–10 with the owner's code, into a temporary database and folder that are then removed. The live data and the maintenance switch are never touched. It replaces the operator drill of [07 §6](07-DEPLOYMENT.md#6-backups-and-restore) and is due monthly; the page shows the date of the last passed drill.

## 10. Disaster recovery (app or server unavailable)

**What the owner keeps outside the server:**
- the latest packages on an external drive;
- the recovery code on paper;
- `APP_KEY`;
- the release digest of the last good release (on the release pull request);
- [07](07-DEPLOYMENT.md) and this document.

**Steps:**
1. Provision a server, or use the existing one, and Coolify (operator, [07 §3](07-DEPLOYMENT.md#3-one-time-setup)).
2. Create the PostgreSQL 18 resource and the roles (`kasir:db-roles-sql`, [07 §3](07-DEPLOYMENT.md#3-one-time-setup)).
3. Deploy the last good release by digest with the same `APP_KEY`, then run `kasir:install` with a temporary owner.
4. Sign in, open Backup & Pemulihan, set the backup key to the **same recovery code**, upload the package, and run §9. A fresh install has no sales, so another `instance_id` is accepted.
5. **Numbering:** the register on the old server is lost, so the restored database is `numbering_blocked`. The operator sets the floors from the last printed receipts and documents (§8), then unblocks.
6. **Check:**
   - `kasir:integrity`;
   - the smoke checks of [07 §5](07-DEPLOYMENT.md#5-release-procedure);
   - a reprint of a known receipt.

   Then point DNS and go live.
7. **If it fails:** the old server's data, if any, is untouched; stop and report.

No agent receives recovery credentials for this. The operator works with the owner.

## 11. Screen: Pengaturan → Backup & Pemulihan (SCR-BACKUP)

**Access:** Owner only (`backup.manage`). The Admin Operasional and the Kasir get 403 on every route, including direct API calls (FT-BACKUP-01). Mobile first; the layout is in [04](04-UI-UX.md).

**Status cards:**
- last automatic backup and its result;
- last verified external copy, or "belum pernah";
- health: verified, overdue, failed, disk;
- the backup key: set or not set, and its `key_id`.

**Actions:**
- **Buat backup sekarang**;
- **Simpan ke drive eksternal** or **Unduh berkas** per package;
- **Periksa berkas di drive**;
- **Pulihkan dari backup**;
- **Atur kunci backup**.

**History:** numbered rows with date `DD-MM-YYYY`, time `HH:mm:ss WIB`, kind, size, stages and result, newest first.

**Messages:** Indonesian; progress for long steps; warnings for overdue external copies (7 days) and failures.

## 12. Acceptance tests

Real PostgreSQL 18 in CI with `pg_dump` and `pg_restore` 18.

| ID | Checks |
|---|---|
| FT-DB-01 | The roles of §2 exist with exactly their rights:<ul><li>`kasir_app` cannot `CREATE`, `DROP`, `TRUNCATE` or `ALTER`, and cannot delete business tables;</li><li>`migrate:fresh` as `kasir_app` fails and changes nothing;</li><li>`kasir_ops` cannot write business tables.</li></ul> |
| FT-DB-02 | The destructive guards:<ul><li>fresh, refresh, reset, rollback, wipe and seed are refused on a `production` database even with `APP_ENV=local`;</li><li>`DemoSeeder` is refused on a database with sales;</li><li>the migration guard rejects destructive migrations;</li><li>`kasir:migrate` refuses without a recent verified backup or with a wrong hash.</li></ul> |
| FT-BACKUP-01 | Every backup route is refused for Admin and Kasir, and needs a recent password confirmation for restore. |
| FT-BACKUP-02 | Backup creation:<ul><li>a package is created, encrypted (no plaintext member is found in it) and verified;</li><li>its manifest and checksums are correct;</li><li>retention keeps 7/4/12 and never deletes the last verified package;</li><li>`DISK_LOW` stops before any write.</li></ul> |
| FT-BACKUP-03 | Rejected packages: tampered, truncated, wrong key, another app, newer schema, path traversal, oversized member, links. Each is refused with no change. |
| FT-RECOVERY-01 | A full database and files recovery into a new database, with the switch and the previous database kept:<ul><li>inventory, cost and financial totals are identical after recovery;</li><li>the restore guard and numbering are preserved;</li><li>numbers issued after the backup are never reissued;</li><li>no register means `numbering_blocked`.</li></ul> |
| FT-RECOVERY-02 | Failure at each step leaves the live database and files unchanged, and the maintenance switch is cleared once the live database is verified. When it cannot be verified, maintenance stays on with the state `attention`. |
| FT-RECOVERY-03 | A backup and a recovery requested together run one at a time. The shared lock blocks a second worker. |
| FT-DEPLOY-01 | The image does not migrate on start. Repeated container starts keep data. The image smoke runs two deploys over the same database and volume and compares counts. |
| E2E-BACKUP-01 | The Owner sees the screen and makes a backup. Saving through the File System Access API reaches `FILE_VERIFIED`, with Chromium's save picker stubbed to a test file. The download fallback is shown when the API is missing. A cancelled save is not marked valid. |

**What automated tests cannot prove:** that a file reached a physical USB drive. That is recorded only by the owner's confirmation, and the first one is checked by the owner during go-live (VS14).
