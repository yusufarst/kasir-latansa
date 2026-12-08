# 07 — Deployment and operations

Status: planning baseline v1.3 (2026-12-05), owner-approved 2026-12-05.

The shared release, backup, preview and server rules are in [COMMON-STANDARD §12](../COMMON-STANDARD.md#12-delivery-and-operations). This file owns Kasir Latansa's:
- boundaries and one-time setup;
- variables;
- release, backup and rollback steps;
- go-live;
- Hostinger Agent prompt.

Related: runtime [02 §6](02-ARCHITECTURE.md#6-runtime-topology); gates [06 §9](06-TEST-SECURITY.md#9-release-gate).

Sanitized: host addresses, access details, resource IDs, credentials and live inventories stay in the owner's private runbook (§11).

## 1. Boundaries

| Kasir Latansa may use | Never touched |
|---|---|
| Its own Coolify project, destination network `kasir-latansa-net`, application, PostgreSQL resource and backups | Latansa Jogja and every legacy resource on the VPS |
| The DNS record `kasir.latansajogja.co.id`, after a conflict check | Any other DNS record |
| The public repository, its Actions and its GHCR package | Global Coolify, Traefik and firewall settings; Docker prune; deleting volumes or networks, except the temporary restore-drill database it created, once its result is recorded; host reinstall |
| The server setting **Concurrent builds = 1**, only with owner approval (D-08) | Whole-VPS restore as a routine rollback; destructive database resets in production |

The current services keep running until the owner authorizes go-live. Production never holds practice or test data (§9).

## 2. Release pipeline

```mermaid
flowchart LR
  PR["Slice pull request"] --> CI["ci.yml: lint, types, Vitest, Pest, build, audits, E2E, Gitleaks, gate"]
  CI -->|agent merges when gate is green| M["main"]
  M --> REL["release.yml: image, image smoke, push to GHCR"]
  REL --> RPR["Release PR: deploy/Dockerfile pinned to the digest"]
  RPR -->|merged only on owner authorization| W["Coolify webhook, watch path deploy/**, queue of one"]
  W --> C["New container: caches only, no migrations"]
  C --> H{"Healthy on /up?"}
  H -->|yes| TR["Traefik switches traffic, old container stops"]
  H -->|no| KEEP["Old container keeps serving, deploy marked failed"]
  TR --> SM["smoke.yml and kasir:integrity"]
  SM -->|failure| RB["Revert the release PR"]
```

### Workflows

**`ci.yml`** runs on pull requests and on `main`:
- Pint, ESLint, Prettier and `tsc`;
- Vitest, and Pest with a PostgreSQL 18 service;
- Vite build, `composer audit` and `npm audit --audit-level=high`;
- Playwright on the `phone` and `desktop` projects;
- Gitleaks;
- a final `gate` job that needs all of the above.

**`release.yml`** runs on pushes to `main` outside `deploy/` and `docs/`:
1. Builds the root `Dockerfile`: base `serversideup/php:8.4-fpm-nginx` pinned by digest, `APP_VERSION` set to the commit SHA.
2. Runs the image smoke with PostgreSQL 18 through Docker Compose:
   - migrations from empty;
   - `/up` and `/version`;
   - `kasir:integrity`;
   - the container runs as a non-root user;
   - the image contains no `.env`, `tests/` or `docs/`;
   - E2E-POS-01 against the image.
3. Pushes `ghcr.io/yusufarst/kasir-latansa` by digest.
4. Opens or updates the single release pull request:
   - it changes `deploy/Dockerfile` to `FROM ghcr.io/yusufarst/kasir-latansa@sha256:…`;
   - its body lists the commits, a migration flag and the gate results;
   - it posts the `gate` commit status on the release pull request. A pull request opened with the workflow token does not start other workflows.

Implementation notes (VS11):
- The image smoke is `.github/release/image-smoke.sh` with `.github/release/compose.smoke.yaml`; it runs the same in CI and in a Cloud session. The smoke stack uses `APP_ENV=staging` only so that `DemoSeeder` can seed the fictional users of E2E-POS-01; every other setting is production's.
- The release workflow waits for the `ci` `gate` of the same commit before it pushes, and the release pull request always comes from the branch `release/next`.
- The image bakes `NGINX_LISTEN_IP_PROTOCOL=ipv4` (Coolify networks are IPv4; NGINX refuses to start on a host without IPv6 otherwise) and the pinned `rclone` 1.76.0, checked by SHA-256 at build time.

**`smoke.yml`** runs on pushes touching `deploy/`, or manually. It waits until `/version` returns the released SHA (15-minute limit), then checks G-07 and G-08 with read-only requests.

### Permissions and protection

- **Workflow permissions:**
  - Default `contents: read`.
  - Only the release job gets `packages: write`, `contents: write`, `pull-requests: write` and `statuses: write`.
  - No `pull_request_target`, no deployment credentials in GitHub and no self-hosted runner.
  - Actions are pinned by commit SHA. Dependabot security updates are never auto-merged.
- **Branch protection on `main`:**
  - A pull request and the `gate` status are required; force pushes are blocked.
  - Private vulnerability reporting is on.
  - The execution agent merges slice PRs when `gate` is green. Release PRs are merged only on owner authorization (D-08).
- **Image contents:** code, `vendor`, built assets and `contracts/`. Never `.env`, tests, docs or private files: `.dockerignore` excludes them, and the image smoke checks that they are absent and that the container runs as a non-root user.

## 3. One-time setup

Server steps are run by the Hostinger Agent (prompt in §12), or by the owner, with owner approval for each step (D-08).

**GitHub** (owner, or the execution agent with the owner's account):
- **G1** Settings → Actions → General:
  - workflow permissions read-only by default;
  - allow GitHub Actions to create pull requests.
- **G2** Branch protection or a ruleset on `main` as in §2.
- **G3** After the first image push, set the GHCR package `kasir-latansa` to **Public** and link it to the repository.

**Server, through the existing Coolify:**
1. **Inventory, read-only (B-03).** Collect:
   - the Coolify version;
   - free CPU, RAM and disk;
   - existing project, destination and resource names;
   - the server's Concurrent builds value;
   - Latansa Jogja's health;
   - DNS for the hostname.

   Stop if the headroom rule of [COMMON-STANDARD §12.8](../COMMON-STANDARD.md#128-resources-and-monitoring) fails.
2. **Destination:** a new Docker network `kasir-latansa-net` on the existing server.
3. **Project:** `kasir-latansa`, environment `production`.
4. **Database:** PostgreSQL 18 resource `kasir-db` on `kasir-latansa-net`.
   - Public access off; limits 1 vCPU / 768 MB.
   - In its terminal, create the login role `kasir_app` (no superuser, create-database or create-role rights) owning database `kasir`.
5. **Source:** a Coolify GitHub App limited to `yusufarst/kasir-latansa`. The owner confirms the installation on GitHub. Watch paths need this; a public-URL source has none.
6. **Application:**
   - source: the GitHub App; branch `main`;
   - build pack Dockerfile with base directory `/deploy`;
   - destination `kasir-latansa-net`; port 8080;
   - domain `https://kasir.latansajogja.co.id`; health check `/up`;
   - auto-deploy on push with watch path `deploy/**`;
   - limits 1 vCPU / 768 MB;
   - persistent storage: the named volume `kasir-latansa-files` mounted at `/var/www/html/storage/app/private` (product photos, and the private logo files `branding/lockup.svg` and `branding/mark.svg` that the owner copies in once, D-10);
   - scheduled task `php artisan schedule:run` every minute (`* * * * *`) in the application container;
   - post-deployment command `php artisan kasir:integrity`.
7. **Variables:** the §4 names, with secrets generated on the server and stored only in Coolify.
8. **DNS:** confirm that no conflicting record or blocking CAA exists, then create only this record, pointing where the other subdomains point. Traefik obtains the certificate.
9. **Shared deployment lock** ([COMMON-STANDARD §12.4](../COMMON-STANDARD.md#124-releases)): Server → Advanced → **Concurrent builds = 1**. It affects Latansa Jogja too, so it needs owner approval.
10. **Backups:**
    - `kasir-db` daily at 02:00 WIB (cron `0 19 * * *` when the server clock is UTC); keep 14 locally.
    - Add the off-server S3-compatible destination (D-09) with 30-day retention.
    - Files: the scheduler runs `app:backup-files` at 03:30 WIB into the Kasir bucket under `files/` (§4 file-copy variables) and `app:prune` at 04:00 WIB.
11. **First release**, when the owner authorizes it:
    1. Merge the first release PR and wait until the deployment is healthy.
    2. In the app terminal, run `php artisan kasir:install` ([03 §10](03-DATABASE.md#10-reference-data-and-installation)).
    3. The temporary owner password is shown once. The owner stores it privately, signs in and changes it.
12. **Verify** G-07 to G-10 and record the setup date in the private runbook.

## 4. Environment variables (names only)

| Group | Variables |
|---|---|
| App | `APP_NAME=Kasir Latansa`, `APP_ENV=production`, `APP_KEY` (unique to this app), `APP_PREVIOUS_KEYS` (old keys kept so rotating `APP_KEY` does not break encrypted 2FA secrets), `APP_DEBUG=false`, `APP_URL=https://kasir.latansajogja.co.id`, `TRUSTED_PROXIES` (the subnet shared with the Coolify proxy, never `*`), `APP_LOCALE=id`, `APP_FALLBACK_LOCALE=id`, `APP_VERSION` (baked into the image) |
| Logging | `LOG_CHANNEL=stderr`, `LOG_LEVEL=warning` |
| Database | `DB_CONNECTION=pgsql`, `DB_HOST` (internal hostname), `DB_PORT=5432`, `DB_DATABASE=kasir`, `DB_USERNAME=kasir_app`, `DB_PASSWORD` |
| Ops worker ([09 §2–§3](09-DATA-PROTECTION.md)) | `OPS_DB_USERNAME=kasir_ops`, `OPS_DB_PASSWORD` (the worker only; falls back to `DB_*` when unset), `KASIR_BACKUPS_PATH`, `KASIR_INCOMING_PATH`, `KASIR_LEDGER_PATH`, `KASIR_CONTROL_PATH`, `KASIR_SHARED_LOCK_PATH` (container mount points of the host paths; defaults are folders under `storage/app`), `KASIR_PG_BIN` (empty: `pg_dump` and `pg_restore` 18 are on `PATH` in the image), `RECOVERY_DB_USERNAME=kasir_recovery`, `RECOVERY_DB_PASSWORD` (the worker only; the maintenance database `postgres`, falls back to `DB_*` when unset) |
| Session and cache | `SESSION_DRIVER=database`, `SESSION_LIFETIME=240`, `SESSION_COOKIE=kasir_latansa_session`, `SESSION_SECURE_COOKIE=true`, `SESSION_DOMAIN` empty (host-only), `CACHE_STORE=database`, `CACHE_PREFIX=kasir_latansa_`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=log` |
| Product | `KASIR_BUSINESS_TZ=Asia/Jakarta`, `KASIR_DISCOUNT=on`, `KASIR_COSTING=on` (D-01, D-04) |
| Image | `AUTORUN_ENABLED=true`, `AUTORUN_LARAVEL_MIGRATION_ISOLATION=true`, `HEALTHCHECK_PATH=/up`, `SSL_MODE=off`, `PHP_OPCACHE_ENABLE=1`, `PHP_FPM_PM_MAX_CHILDREN=8`, `PHP_MEMORY_LIMIT=256M`, `PHP_MAX_EXECUTION_TIME=30`, `PHP_UPLOAD_MAX_FILE_SIZE=10M`, `PHP_POST_MAX_SIZE=12M`, `NGINX_CLIENT_MAX_BODY_SIZE=12M` |
| Files and file copy | `FILESYSTEM_DISK=local` (the volume); rclone remote `offsite` from `RCLONE_CONFIG_OFFSITE_TYPE=s3`, `RCLONE_CONFIG_OFFSITE_PROVIDER`, `RCLONE_CONFIG_OFFSITE_ENDPOINT`, `RCLONE_CONFIG_OFFSITE_REGION`, `RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID`, `RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY`; `KASIR_FILES_BUCKET` (D-09) |

`.env.example` in the repository mirrors these names with placeholders.

## 5. Release procedure

1. `release.yml` opens or updates the release PR with the digest, changes, migration flag and gate results.
2. The owner authorizes the release, either by merging it or by telling the execution agent to merge that PR.
3. Before merging, the operator checks:
   - neither app has a deployment queued or running in Coolify (shared deployment lock, COMMON-STANDARD §12.4);
   - Latansa Jogja answers on `/up` (G-08 baseline);
   - the latest backup is less than 26 hours old.
4. If the release has migrations:
   - run **Back up now** for `kasir-db` and wait for success;
   - for data-changing migrations, also save `php artisan kasir:integrity --snapshot --json` privately (G-06);
   - release outside opening hours.
5. Merge the release PR (G-12).
6. Watch the Coolify deployment: migrations, health check, post-deployment integrity output.
7. After the deployment:
   - the smoke workflow confirms G-07 and G-08;
   - the operator opens the Kasir screen and prints a test receipt from **Perangkat ini**, without making a sale;
   - the release result (version, image digest, smoke result) is recorded on the release pull request.
8. On any failure, go to §7.

## 6. Backups and restore

These follow [COMMON-STANDARD §12.5](../COMMON-STANDARD.md#125-backups-and-restore).

- **Scheduled:**
  - A daily Coolify backup of `kasir-db` keeps 14 copies on the server.
  - **Off-server (D-09):** the shared free-tier provider, with a private bucket and key for Kasir.
  - Until D-09 is decided, the owner downloads a weekly dump into encrypted personal storage, and the gap is reported.
  - **Files:** `app:backup-files` at 03:30 WIB runs `rclone sync` from the volume to `offsite:{KASIR_FILES_BUCKET}/files/current/`, moving replaced or deleted files to `files/deleted/<date>/`, which is purged after 90 days. Until D-09 is decided it logs a warning and the gap is reported; product photos can be taken again, and business records are in the database.
- **Before releases with migrations:** a manual backup (G-06).
- **Restore drill (G-10, before go-live and monthly):**
  1. Create a temporary PostgreSQL 18 resource in the project, with no public access.
  2. Import the latest backup, and copy `files/current/` of the latest file backup into a temporary folder in the app container.
  3. Run `php artisan kasir:integrity --db-url=… --files=…` from the app container against both (the photo-file check included).
  4. Compare with the snapshot saved for that backup and record the result privately.
  5. Delete the temporary resource and folder.

  Never restore over production during a drill.
- **Real data loss (incident only):**
  1. Put the app in maintenance (`php artisan down`).
  2. Back up the current database first.
  3. Restore into a new database and verify integrity.
  4. Switch the connection. If the files volume was lost too, restore `files/current/` into it with rclone.
  5. Reconcile the numbering before anything is sold: run `kasir:numbering-floor` with the last number on paper for each outlet and document type of the affected days, and `kasir:numbering-floor product-code` once ([03 §7](03-DATABASE.md#7-numbering-and-business-day)); then `kasir:integrity`, and only then `php artisan up`.
  6. Re-enter or reconcile anything recorded after the backup time, from receipts and the audit log.

  Newer business records are never overwritten without being saved first.

## 7. Rollback

| Situation | Action |
|---|---|
| Bad code, schema unchanged or expanded | Revert the release PR (previous digest in `deploy/Dockerfile`); expand-only migrations keep the old code working |
| Health check fails | Nothing to do for users: the old container keeps serving; fix forward |
| Migration defect | Fix forward with a new migration; never `migrate:rollback`, `migrate:fresh` or `db:wipe` in production |
| Data damaged | Incident restore (§6) |

## 8. Resources and monitoring

- **After go-live, review:**
  - the limits from 02 §6 against container CPU and RAM in Coolify;
  - database size (an estimate of about 1 GB per year at 500 sales a day);
  - backup storage (14 dumps);
  - the files volume and its off-server copy (about 0.2 MB per product photo with its variants, so 5,000 products ≈ 1 GB).
- **Signals:**
  - Coolify container status, logs, health checks and notifications;
  - post-deploy integrity output;
  - Beranda attention items.
- No paid monitoring. An external free uptime check on `/up` is optional (NEXT).

## 9. Go-live sequence

1. **Setup and first release** (§3), then `kasir:install`.
2. **Device checks on production that create no business data:**
   - **Perangkat ini** scanner diagnostics (HW-01, HW-02);
   - test receipt and print setup (HW-03 test receipt, HW-05);
   - installation (HW-06).
3. **Practice in the preview Codespace** ([COMMON-STANDARD §12.6](../COMMON-STANDARD.md#126-preview-environment)), with synthetic data:
   - staff training and UX validation (06 §7);
   - every receipt type (HW-03);
   - counter resilience (HW-04).
4. **Real setup in production:**
   - users;
   - products, by form or import (D-07);
   - opening stock as TB *Stok awal*;
   - outlet and receipt settings, payment methods;
   - device setup.
5. **Opening day:** observe, log issues and fix them through the normal release procedure.

Production is never wiped and never receives practice data.

## 10. Owner checklist summary

**Approvals:**
- D-08;
- Concurrent builds = 1 (§3.9);
- the DNS record (§3.8);
- the GitHub App installation (§3.5);
- the backup destination (D-09);
- authorization of the first and each later release.

**Inputs for `kasir:install`:** outlet code and name, owner username and name.

**Then:**
1. Change the password and set 2FA if D-10 requires it.
2. Review the restore drill result.
3. Run the practice sessions in the preview.
4. Give the go-live decision at CP-5.

## 11. Private runbook boundary

Kept outside this repository:
- the VPS address and access;
- the Coolify URL and accounts;
- resource identifiers;
- database and backup credentials and `APP_KEY`;
- live inventory and VPS reports;
- Latansa Jogja internals;
- integrity snapshots and restore evidence.

## 12. Hostinger Agent prompt (copy-ready)

The owner pastes this into the Hostinger Agent of the existing VPS. It holds no secrets and no host details.

```text
You are the server operator for Kasir Latansa on this VPS. Work only through the existing Coolify.
Specification (public): https://github.com/yusufarst/kasir-latansa - docs/07-DEPLOYMENT.md sections 1, 3-7
and COMMON-STANDARD.md section 12. Goal: provision https://kasir.latansajogja.co.id exactly as specified,
deploy it when I authorize a release, verify health, and troubleshoot only this application.

Rules for every step:
1. Start read-only. Report the Coolify version; free CPU, RAM and disk; existing project, destination and
   resource names; the server's "Concurrent builds" value; whether https://app.latansajogja.co.id/up answers;
   and any DNS records for kasir.latansajogja.co.id. Then propose a numbered plan and wait for my approval
   before each change.
2. Create or change only resources named kasir-latansa, kasir-latansa-net, kasir-latansa-files or kasir-db. Treat everything
   else (Latansa Jogja, legacy applications, their databases, volumes and networks, global Coolify, Traefik,
   firewall and DNS settings) as read-only.
3. Never run docker prune; never delete volumes, networks or images, except the temporary restore-drill
   database resource you created, after its result is recorded; never drop or reset a database or run
   migrate:fresh, migrate:rollback or db:wipe; never restart Coolify or Traefik; never change the firewall,
   reinstall packages or restore the whole server; never change DNS beyond the kasir record.
4. Never show secrets in chat. Generate them on the server and store them only as Coolify variables.
5. Do not bypass Coolify with raw docker commands. If a step cannot be done through Coolify, stop and give
   me the exact Coolify UI steps instead.
6. One deployment at a time: confirm that neither Kasir Latansa nor Latansa Jogja has a deployment queued or
   running in Coolify before you start one.
7. After every change, check that https://app.latansajogja.co.id/up still answers as before and, once
   deployed, that https://kasir.latansajogja.co.id/up returns 200. If anything degrades, stop and report.

Setup (docs/07-DEPLOYMENT.md section 3, steps 1-10, each after my approval): inventory; destination
network kasir-latansa-net; project kasir-latansa; PostgreSQL 18 resource kasir-db (public access off,
1 vCPU / 768 MB, login role kasir_app owning database kasir, no superuser rights); GitHub App source limited
to yusufarst/kasir-latansa (I approve the installation on GitHub); application (Dockerfile build pack, base
directory /deploy, port 8080, health check /up, watch path deploy/**, 1 vCPU / 768 MB, persistent volume
kasir-latansa-files mounted at /var/www/html/storage/app/private, scheduled task "php artisan schedule:run"
every minute, post-deployment command php artisan kasir:integrity); variables from section 4, including the
file-copy variables for the bucket I provide; DNS record after a conflict check; Concurrent builds = 1 (only
after I confirm); daily database backup at 02:00 WIB keeping 14, plus the off-server destination I provide.

Deploy: when I say a release PR is merged, watch the Coolify deployment and report the migration output,
health check and kasir:integrity result. For the first release, after it is healthy, run
php artisan kasir:install in the application terminal with the values I give you and tell me only that the
temporary password was shown; I read it myself.

Troubleshoot: read the logs, report the cause and propose a fix. You may restart only the kasir-latansa
application. Finish every session with a short report: what changed (names only), verification results,
and anything left for me.
```
