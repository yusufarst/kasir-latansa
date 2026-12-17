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
| Its own Coolify project, destination network `kasir-latansa-net`, the applications `kasir-latansa` and `kasir-latansa-ops`, the PostgreSQL resource `kasir-db`, the files volume and the host folders under `/srv/latansa/kasir` ([09 §3](09-DATA-PROTECTION.md#3-containers)) | Latansa Jogja and every legacy resource on the VPS |
| The DNS record `kasir.latansajogja.co.id`, after a conflict check | Any other DNS record |
| The public repository, its Actions and its GHCR package | Global Coolify, Traefik and firewall settings; Docker prune; deleting volumes, networks or backup folders; host reinstall |
| The server setting **Concurrent builds = 1**, only with owner approval (D-08) | Whole-VPS restore as a routine rollback; destructive database resets in production |

The current services keep running until the owner authorizes go-live. Production never holds practice or test data (§9).

## 2. Release pipeline

```mermaid
flowchart LR
  PR["Slice pull request"] --> CI["ci.yml: lint, types, Vitest, Pest, build, audits, E2E, Gitleaks, gate"]
  CI -->|agent merges when gate is green| M["main"]
  M --> REL["release.yml: image, image smoke, push to GHCR"]
  REL --> RPR["Release PR: deploy/Dockerfile and deploy/ops/Dockerfile pinned to the digest"]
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

**`release.yml`** runs on pushes to `main` outside `deploy/` and `docs/`, in two jobs (KASIR-NEW-06): `build` (steps 1–2, read-only token) runs everything that executes third-party code, the Docker build, npm install scripts and Playwright, records the image ID right after the build and hands the saved image on as a one-day artifact; `release` (steps 3–4, the write token) runs only the runner's own Docker and `gh`, loads the image and pushes it only when its ID is the one built and smoked. A Vitest check (`tests/js/workflows.test.ts`) fails when a job that may write runs npm, npx, Composer, Playwright or a setup action.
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
   - it changes `deploy/Dockerfile` to `FROM ghcr.io/yusufarst/kasir-latansa@sha256:…`, and `deploy/ops/Dockerfile` to the same digest with the worker's command (`php artisan kasir:ops`), `STOPSIGNAL SIGTERM` and a process health check;
   - its body lists the commits, the gate results and a migration flag with the names of the migrations added since the release in production and their `kasir:migrate --expect` hash;
   - the release commit may differ from the released `main` commit only in those two files; the job checks this before it pushes;
   - it posts the `gate` commit status on the release commit, only after everything above passed: the `ci` `gate` of the released `main` commit, the image smoke and E2E-POS-01 against the image, and the push by digest. The status is tied to that exact commit, so any later push to `release/next` needs a new release run.

   GitHub does create a `ci` run for the release pull request, but because the workflow token (`github-actions[bot]`) pushed the commit, it holds that run with the conclusion `action_required` until a maintainer approves it (observed on #16, VS15 F1). The posted `gate` status does not depend on that run. Approving it is optional: it repeats the full `ci` on the release commit, whose source is the already verified `main` commit. Never mark it successful by hand or skip it in its place.

Implementation notes (VS11):
- The image smoke is `.github/release/image-smoke.sh` with `.github/release/compose.smoke.yaml`; it runs the same in CI and in a Cloud session. The smoke stack uses `APP_ENV=staging` only so that `DemoSeeder` can seed the fictional users of E2E-POS-01; every other setting is production's.
- The release workflow waits for the `ci` `gate` of the same commit before it pushes, and the release pull request always comes from the branch `release/next`.
- The image bakes `NGINX_LISTEN_IP_PROTOCOL=ipv4` (Coolify networks are IPv4; NGINX refuses to start on a host without IPv6 otherwise) and the pinned `rclone` 1.76.0, checked by SHA-256 at build time.

**`smoke.yml`** runs on pushes touching `deploy/`, or manually, with read-only requests (`scripts/smoke.sh edge` and `scripts/smoke.sh sibling`). While HTTP Basic Auth restricts the app (pre-acceptance), it checks only the edge (HTTPS redirect, trusted certificate, `401` with `WWW-Authenticate: Basic`), does **not** verify `/version`, and prints `NOT VERIFIED`; proof that `/version` equals the released SHA must come from the authenticated `smoke` scheduled task on `kasir-latansa-ops` and be recorded on the release pull request (§5 step 7). Once Basic Auth is removed, it waits within a single 15-minute deadline until `/up` and `/version` return the released SHA and runs the full G-07 checks. For G-08 it auto-detects Latansa Jogja on `/up` (`200` healthy, `401` with `WWW-Authenticate: Basic` restricted at edge / `NOT VERIFIED`, `5xx`/timeout/unresponsive host fails).

### Permissions and protection

- **Workflow permissions:**
  - Default `contents: read`.
  - Only the `release` job of `release.yml` gets `packages: write`, `contents: write`, `pull-requests: write`, `statuses: write` (and `actions: read` to fetch the image artifact); it runs no third-party code. The `build` job before it has `contents: read`.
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
   - Public access off; limits 1 vCPU / 768 MB; initial database `kasir`.
   - Coolify's superuser stays in Coolify. The application roles are created at the first release (step 11), from the release image.
5. **Source:** a Coolify GitHub App limited to `yusufarst/kasir-latansa`. The owner confirms the installation on GitHub. Watch paths need this; a public-URL source has none.
6. **Host paths** ([09 §3](09-DATA-PROTECTION.md#3-containers)), outside Docker volumes so that no deploy or cleanup removes them:
   - create `/srv/latansa/kasir/backups`, `/srv/latansa/kasir/incoming`, `/srv/latansa/kasir/ledger` and `/srv/latansa/kasir/control`, owner uid and gid 33 (`www-data` in the image), mode `0750`;
   - create `/srv/latansa/shared/locks` the same way only if it does not exist. If it exists (Latansa Jogja's ops worker), leave it unchanged and report its owner and mode.
7. **Applications.** Both use the GitHub App source, branch `main`, build pack Dockerfile, destination `kasir-latansa-net`, auto-deploy on push with watch path `deploy/**`, and the same image digest through the release pull request. This is the only deployment trigger ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 4): no workflow calls Coolify. While GitHub cannot reach Coolify’s webhook (dashboard behind an SSH tunnel), the deployment coordinator queues one deployment of the merged commit through the Coolify MCP after the owner-authorized merge.

   | | `kasir-latansa` (web) | `kasir-latansa-ops` (worker) |
   |---|---|---|
   | Base directory | `/deploy` | `/deploy/ops` (its Dockerfile sets the command `php artisan kasir:ops`, stop signal `SIGTERM` and a process health check) |
   | Domain and port | `https://kasir.latansajogja.co.id`, port 8080, health check `/up` | none: no domain, no published port; Coolify's HTTP health check off (the image's own check is used) |
   | Limits | 1 vCPU / 768 MB | 0.5 vCPU / 512 MB |
   | Named volume `kasir-latansa-files` at `/var/www/html/storage/app/private` | read-write | read-write (the same volume) |
   | `/srv/latansa/kasir/backups` | read-only | read-write |
   | `/srv/latansa/kasir/incoming` | read-write | read-write |
   | `/srv/latansa/kasir/ledger` | read-write | read-only |
   | `/srv/latansa/kasir/control` | read-only | read-write |
   | `/srv/latansa/shared/locks` | none | read-write |
   | Scheduled task | `php artisan schedule:run` every minute (`* * * * *`) | none |
   | Post-deployment command | `php artisan kasir:integrity` | none |

   Each host path is mounted at the same path inside the container. If Coolify cannot mount one named volume in two applications, stop and report: the owner decides.

   The volume holds product photos and the private logo files `branding/lockup.svg` and `branding/mark.svg` that the owner copies in once (D-10).
8. **Variables:** the §4 names for each application, with secrets generated on the server and stored only in Coolify. The web application never receives `OPS_DB_*`, `RECOVERY_DB_*` or the migrator password.
9. **DNS (owner, at Cloudflare):** the domain’s authoritative nameservers are Cloudflare’s, so a record in Hostinger’s DNS zone has no effect. Confirm that no conflicting record or blocking CAA exists, then create only `A kasir → <VPS IPv4>` with proxy status **DNS only** (Traefik obtains the certificate through the HTTP challenge; a proxied record needs SSL mode Full (strict) and is the owner’s later choice). Never change the root or `www`. Verify with a public resolver before the first release.
10. **Shared deployment lock** ([COMMON-STANDARD §12.4](../COMMON-STANDARD.md#124-releases)): Server → Advanced → **Concurrent builds = 1**. It affects Latansa Jogja too, so it needs owner approval. *Done 2026-12-11 under the owner’s Phase 1 authorization.*
11. **First release**, when the owner authorizes it ([09 §2](09-DATA-PROTECTION.md#2-database-identities), [09 §5](09-DATA-PROTECTION.md#5-schema-changes)), with the first-install bootstrap of [COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 5 (Latansa Jogja has no deployed application yet; empty-database attestation instead of a pre-migration backup) and the pre-acceptance restriction of item 3 (Basic Auth on the route, set by the owner in Coolify, before the first deployment):
    1. Merge the first release pull request. The worker starts; the web application stays unhealthy (`/up` 503, empty database), which is expected.
    2. **Roles,** in the worker's terminal, with the Coolify superuser typed when asked:
       - `php artisan kasir:db-roles-sql | psql "host=<kasir-db internal host> dbname=kasir user=<superuser>"`;
       - then, in `psql` with the same login, `\password kasir_migrator`, `\password kasir_app`, `\password kasir_ops` and `\password kasir_recovery`.

       The owner types the migrator password and keeps it in their password manager only. The other three go straight into Coolify variables: `kasir_app` into the web's `DB_*`, `kasir_ops` into the worker's `DB_*` and `OPS_DB_*`, `kasir_recovery` into the worker's `RECOVERY_DB_*`. Redeploy the worker.
    3. **Schema,** in the worker's terminal: `php artisan kasir:migrate` prints the pending migrations and their hash; compare it with the release pull request, then run `php artisan kasir:migrate --expect=<hash>`, and the owner types the migrator password. A database that has never been migrated needs no backup first.
    4. Redeploy the web application and wait until `/up` answers 200.
    5. In the web application's terminal, run `php artisan kasir:install` ([03 §10](03-DATABASE.md#10-reference-data-and-installation)). The temporary owner password is shown once; the owner stores it privately, signs in and changes it.
    6. **Backups,** by the owner in Pengaturan → Backup & Pemulihan: **Atur kunci backup** (the recovery code goes on paper, [09 §6.2](09-DATA-PROTECTION.md#62-encryption)), **Buat backup sekarang** until it is VERIFIED, then **Simpan ke drive eksternal** and the confirmation, and a first **Uji pemulihan** (G-10).
12. **Verify** G-07 to G-10 and record the setup date in the private runbook.

### 3.1 State provisioned in Phase 1 (2026-12-11) and Coolify specifics

Steps 2–4 and 7–8 were done through the Coolify MCP without any deployment; step 10 is done. What Coolify does differently from the plan above:
- **Source.** Both applications use the GitHub App `latansa-production-deployer` (switched 2026-12-12 through the API, auto-deploy off). Coolify stores the repository ID at the next deployment; until then push events match no application. `deploy/` exists only in the release pull request, so neither application can build before a release is merged.
- **Files volume.** Coolify prefixes a volume name with the application identifier. The worker’s storage was renamed to the web application’s volume name, so both mount one Docker volume. Never delete either application with its volumes.
- **Host paths.** Coolify directory mounts create a missing host directory as root and cannot be read-only. Before the first deployment the owner or the Hostinger Agent sets `/srv/latansa/kasir/*` to owner uid and gid 33, mode `0750` (and `/srv/latansa/shared/locks` only if Latansa Jogja does not own it yet). The read-only column of step 7 is enforced by the code, not by the mount.
- **Database.** `kasir-db` runs PostgreSQL 18 from the CI image digest, no public port, 1 vCPU and 768 MB; the superuser password was generated by Coolify and is never read by an agent.
- **Before the first deployment:**
  - `APP_KEY` is set (2026-12-12): one key in both applications, runtime only, generated in memory by a coordinator script and sent straight to Coolify’s MCP endpoint, never printed; the owner copies it from Coolify into the password manager.
  - HTTP Basic Auth is on for the web application with a generated password; the owner replaces it with their own ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 3). Basic Auth covers every path, so the public smoke checks only the edge until acceptance; the application checks run in the authenticated server-side smoke (§5 step 7).
  - `TRUSTED_PROXIES` is set on the web application (2026-12-12) to the subnet of `kasir-latansa-net`, which the owner read on the server with `docker network inspect kasir-latansa-net -f "{{(index .IPAM.Config 0).Subnet}}"`. Only the Coolify proxy reaches port 8080 and nothing is published, so that subnet is the narrowest stable scope (the proxy's own address changes when it restarts). If the network is ever recreated, read the subnet again. The worker serves no HTTP and needs none. The authenticated smoke proves it: HSTS and https redirects appear only for a trusted proxy.
  - The database passwords follow step 11.
  - The scheduled task exists disabled and is enabled once `/up` answers 200.

### 3.2 Coolify’s SSH access to its own host

Coolify manages this server over SSH from its own container. The server forbids root login (`PermitRootLogin no`), so the owner added one narrow exception in the OpenSSH configuration:

```
Match User root Address 10.0.1.7 LocalAddress 10.0.0.1
    PermitRootLogin prohibit-password
    AuthenticationMethods publickey
```

`10.0.1.7` is the Coolify container’s address and `10.0.0.1` the host’s address that container reaches. Root login from anywhere else stays forbidden. **The rule depends on the container’s address**, which can change when Coolify is upgraded or recreated or the Docker network is rebuilt. Then Coolify shows the server unreachable again.

Recovery (owner or Hostinger Agent, nothing else changed):
1. Read the new addresses: `docker inspect -f "{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}" coolify` and the gateway of that network (`docker network inspect coolify`).
2. Edit only the `Address` and `LocalAddress` values of the `Match` block. Never widen it to all addresses or turn on root login with a password.
3. `sshd -t`, then `systemctl reload ssh` (reload, not restart). Confirm with `sshd -T -C user=root,addr=<new container address>,laddr=<new local address>,host=x | grep permitrootlogin` (expect `without-password`), and that external root login is still refused.
4. Coolify → Servers → localhost → Validate.

### 3.3 Public GitHub webhook endpoint (2026-12-11)

One endpoint serves the GitHub App `latansa-production-deployer` for both repositories: `https://webhook.latansajogja.co.id`. In Coolify’s GitHub App form it is the custom webhook endpoint, entered without `/webhooks` and without a trailing slash. DNS is a Cloudflare `A` record, DNS only. The Traefik dynamic configuration `latansa-github-webhook.yaml` (Coolify → Servers → localhost → Proxy → Dynamic Configurations) does three things:
- **Event route.** Only `POST /webhooks/source/github/events` on that host reaches Coolify (`http://coolify:8080`), behind a rate limit and a 25 MB body limit. Coolify checks `X-Hub-Signature-256` against the app’s webhook secret.
- **Setup callbacks.** `GET /webhooks/source/github/redirect` and `/install` need a signed-in Coolify session and a one-time state (Coolify 4.7.6 `routes/webhooks.php`), so Traefik answers them with a temporary redirect to the owner’s SSH tunnel origin (`http://localhost:18000`). If the tunnel port changes, change the `replacement` in that file.
- **Everything else.** Every other path and method on the host falls to Coolify’s 503 catch-all. The dashboard, API, MCP and websockets stay behind the tunnel, and port 8000 stays closed.

Auto-deploy stays off on both applications (Coolify deploys a push only when `is_auto_deploy_enabled` is true) until the owner authorizes it. Verified 2026-12-11:
- Let’s Encrypt certificate;
- an unsigned or wrongly signed event is rejected;
- callbacks answer 302 to the tunnel;
- `/`, `/login`, `/api/*`, `/mcp`, `/app/`, `/terminal/ws` and other webhook paths answer 503;
- only ports 22, 80 and 443 are open publicly.

## 4. Environment variables (names only)

| Group | Variables |
|---|---|
| App | `APP_NAME=Kasir Latansa`, `APP_ENV=production`, `APP_KEY` (unique to this app), `APP_PREVIOUS_KEYS` (old keys kept so rotating `APP_KEY` does not break encrypted 2FA secrets), `APP_DEBUG=false`, `APP_URL=https://kasir.latansajogja.co.id`, `TRUSTED_PROXIES` (the subnet shared with the Coolify proxy, never `*`), `APP_LOCALE=id`, `APP_FALLBACK_LOCALE=id`, `APP_VERSION` (baked into the image) |
| Logging | `LOG_CHANNEL=stderr`, `LOG_LEVEL=warning` |
| Database | `DB_CONNECTION=pgsql`, `DB_HOST` (internal hostname), `DB_PORT=5432`, `DB_DATABASE=kasir`, `DB_USERNAME`, `DB_PASSWORD`: `kasir_app` in the web application, `kasir_ops` in the worker ([09 §2](09-DATA-PROTECTION.md#2-database-identities)) |
| Ops worker ([09 §2–§3](09-DATA-PROTECTION.md)) | Worker only: `OPS_DB_USERNAME=kasir_ops`, `OPS_DB_PASSWORD`, `RECOVERY_DB_USERNAME=kasir_recovery`, `RECOVERY_DB_PASSWORD` (the maintenance database `postgres`), `CACHE_STORE=array` and `SESSION_DRIVER=array` (`kasir_ops` writes no cache or session table). Both applications: `KASIR_BACKUPS_PATH=/srv/latansa/kasir/backups`, `KASIR_INCOMING_PATH=/srv/latansa/kasir/incoming`, `KASIR_LEDGER_PATH=/srv/latansa/kasir/ledger`, `KASIR_CONTROL_PATH=/srv/latansa/kasir/control`, `KASIR_SHARED_LOCK_PATH=/srv/latansa/shared/locks`; `KASIR_PG_BIN` empty (`pg_dump`, `pg_restore` and `psql` 18 are on `PATH` in the image). Never set anywhere: the migrator password, typed only when `kasir:migrate` asks |
| Session and cache | Web: `SESSION_DRIVER=database`, `SESSION_LIFETIME=240`, `SESSION_COOKIE=kasir_latansa_session`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true` (the default; a temporary password flashed once never sits in plain text in the `sessions` table), `SESSION_DOMAIN` empty (host-only), `CACHE_STORE=database`, `CACHE_PREFIX=kasir_latansa_`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=log` |
| Product | `KASIR_BUSINESS_TZ=Asia/Jakarta`, `KASIR_DISCOUNT=on`, `KASIR_COSTING=on` (D-01, D-04), `KASIR_OWNER_2FA=on` (D-10: the Owner must turn on two-step verification at the first sign-in and keep the recovery codes somewhere safe; off only in test and preview environments) |
| Image | Baked into the image, not set in Coolify: `AUTORUN_ENABLED=true`, `AUTORUN_LARAVEL_MIGRATION=false` (never migrates on start), `HEALTHCHECK_PATH=/up`, `NGINX_LISTEN_IP_PROTOCOL=ipv4`. Tunable: `SSL_MODE=off`, `PHP_OPCACHE_ENABLE=1`, `PHP_FPM_PM_MAX_CHILDREN=8`, `PHP_MEMORY_LIMIT=256M`, `PHP_MAX_EXECUTION_TIME=30`, `PHP_UPLOAD_MAX_FILE_SIZE=10M`, `PHP_POST_MAX_SIZE=12M`, `NGINX_CLIENT_MAX_BODY_SIZE=12M` |
| Files and file copy | `FILESYSTEM_DISK=local` (the volume); rclone remote `offsite` from `RCLONE_CONFIG_OFFSITE_TYPE=s3`, `RCLONE_CONFIG_OFFSITE_PROVIDER`, `RCLONE_CONFIG_OFFSITE_ENDPOINT`, `RCLONE_CONFIG_OFFSITE_REGION`, `RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID`, `RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY`; `KASIR_FILES_BUCKET` (D-09) |

`.env.example` in the repository mirrors these names with placeholders.

## 5. Release procedure

1. `release.yml` opens or updates the release pull request: the digest for both applications (`deploy/Dockerfile`, `deploy/ops/Dockerfile`), the commits, the gate results and the migration flag with the new migration names and their hash.
2. The owner authorizes the release, either by merging it or by telling the execution agent to merge that pull request. **A release with migrations needs a second, explicit authorization for the migration** ([09 §5](09-DATA-PROTECTION.md#5-schema-changes)).
3. Before merging, the operator checks:
   - neither app has a deployment queued or running in Coolify (shared deployment lock, COMMON-STANDARD §12.4);
   - Latansa Jogja answers `200` or `401` with `WWW-Authenticate: Basic` on `/up` (G-08 baseline; `scripts/smoke.sh sibling` auto-detects this without a manual flag, and fails on `5xx`, unexpected status, or timeout) ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 5);
   - Backup & Pemulihan shows a VERIFIED backup less than 26 hours old.
4. **Without migrations:** merge the release pull request (G-12). Both applications redeploy.
5. **With migrations,** outside opening hours:
   1. The owner runs **Buat backup sekarang** and waits for VERIFIED (the pre-migration backup; for data-changing migrations also save `php artisan kasir:integrity --snapshot --json` privately, G-06).
   2. Merge the release pull request within the next hour. The worker comes up on the new image; the new web container stays unhealthy (`/up` 503) while the previous one keeps serving.
   3. In the **new** worker's terminal: `php artisan kasir:migrate`, compare the printed hash with the release pull request, then `php artisan kasir:migrate --expect=<hash>`; the owner types the migrator password. It refuses without a verified backup newer than 60 minutes, with another hash, or with a destructive migration.
   4. Redeploy the web application if its deployment gave up waiting, and wait for `/up` 200.
6. Watch the Coolify deployments: health checks and the post-deployment integrity output.
7. After the deployment:
   - the smoke workflow (`scripts/smoke.sh edge` and `scripts/smoke.sh sibling`) confirms the edge (HTTPS redirect, trusted certificate valid for 14 days) and G-08 (`200` healthy, or `401` with `WWW-Authenticate: Basic` as restricted/edge-verified). While Basic Auth restricts the app, GitHub smoke checks only the edge (`401`), does **not** verify `/version`, and prints `/version NOT VERIFIED`;
   - **authenticated smoke (mandatory while Basic Auth is active):** the coordinator runs the worker's Coolify scheduled task `smoke` (Coolify MCP, execute) and records its `/version` = released SHA proof on the release pull request. It runs `scripts/smoke.sh app` inside `kasir-latansa-ops` through `coolify-proxy:443` with the real certificate and host, authenticated with the worker variable `SMOKE_BASIC_AUTH` (`user:password`, set only by the owner, never in GitHub), and checks `/version` = the image's `APP_VERSION`, `/up` 200, the sign-in page, HSTS, cookie flags, https redirects and no debug output. G-07 passes only when this authenticated run succeeds (confirming `/version` matches the released SHA) and the deploy log shows `kasir:integrity` passed;
   - the operator opens the Kasir screen and prints a test receipt from **Perangkat ini**, without making a sale;
   - **release PR checklist record (mandatory):** record the released version (`/version` output from the authenticated `smoke` task while Basic Auth is active, or from `smoke.yml` after acceptance), image digest, G-07/G-08 smoke result, and `kasir:integrity` result on the release pull request.
8. On any failure, go to §7. A failed migration or deployment is never fixed with a destructive command ([09 §1](09-DATA-PROTECTION.md#1-rules-that-never-change)).

## 6. Backups and restore

Backups, external copies, recovery and the restore drill are the app's own, run by the ops worker and the Owner's Backup & Pemulihan screen: the single home is [09 §6–§10](09-DATA-PROTECTION.md#6-backups). In short:
- **Daily** at 02:00 WIB, encrypted and verified on the host path; retention 7 daily, 4 weekly, 12 monthly ([09 §6.4](09-DATA-PROTECTION.md#64-schedule-and-retention)).
- **External copy** by the owner to a drive at least weekly ([09 §7](09-DATA-PROTECTION.md#7-external-backup-from-the-browser)); the app warns after 7 days without one.
- **Before releases with migrations:** a manual backup (§5, G-06).
- **Restore drill (G-10), before go-live and monthly:** **Uji pemulihan** on the screen, into a temporary database that the worker removes afterwards ([09 §9.1](09-DATA-PROTECTION.md#91-restore-drill-uji-pemulihan)). Never over production.
- **Real data loss:** **Pulihkan dari backup**, which restores into a new database and switches by rename, keeping the previous database ([09 §9](09-DATA-PROTECTION.md#9-recovery)); numbering is reconciled before anything is sold ([09 §8](09-DATA-PROTECTION.md#8-issuance-register-and-numbering-after-a-restore)). Server loss: [09 §10](09-DATA-PROTECTION.md#10-disaster-recovery-app-or-server-unavailable).
- **Files off-server (D-09, optional):** `app:backup-files` at 03:30 WIB copies the files volume with rclone to `offsite:{KASIR_FILES_BUCKET}/files/current/` when the §4 file-copy variables are set; until then it logs a warning. Product photos are also inside every package.
- Coolify's own scheduled backup of `kasir-db` may be kept as an extra copy; it is not the recovery path and is not counted.

## 7. Rollback

| Situation | Action |
|---|---|
| Bad code, schema unchanged or expanded | Revert the release PR (previous digest in `deploy/Dockerfile` and `deploy/ops/Dockerfile`); expand-only migrations keep the old code working |
| Health check fails | Nothing to do for users: the old container keeps serving; fix forward |
| Migration defect | Fix forward with a new migration; never `migrate:rollback`, `migrate:fresh` or `db:wipe` in production |
| Data damaged | **Pulihkan dari backup** ([09 §9](09-DATA-PROTECTION.md#9-recovery)) |

## 8. Resources and monitoring

- **Budget** ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 6): 3 GB RAM and 40 GB storage for the whole project.
  - Enforced memory limits: web 768 MB + database 768 MB + ops worker 512 MB = 2,048 MB; CPU 1 + 1 + 0.5 vCPU.
  - The remaining ~1 GB of the RAM budget is headroom for a later limit increase, not an allocation.
  - The 40 GB storage figure is a reservation and is **not enforced** (no volume or host-path quota); watch it here.
- **After go-live, review:**
  - the limits from 02 §6 against container CPU and RAM in Coolify;
  - database size (an estimate of about 1 GB per year at 500 sales a day);
  - backup packages on `/srv/latansa/kasir/backups` (up to 23 by retention, plus manual ones) and the server's free disk (the app warns above 80 %);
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
- Concurrent builds = 1 (§3.10);
- the DNS record (§3.9);
- the GitHub App installation (§3.5);
- the host paths (§3.6);
- the optional off-server file copy (D-09);
- authorization of the first and each later release, and separately of each migration (§5).

**Kept only by the owner:** the migrator password (password manager), the backup recovery code (paper), `APP_KEY` and the external backup drive ([09 §10](09-DATA-PROTECTION.md#10-disaster-recovery-app-or-server-unavailable)).

**Inputs for `kasir:install`:** outlet code and name, owner username and name.

**Then:**
1. Change the password and set 2FA if D-10 requires it.
2. Set the backup key, make the first external copy and run **Uji pemulihan** (§3.11).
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
Specification (public): https://github.com/yusufarst/kasir-latansa - docs/07-DEPLOYMENT.md sections 1, 3-7,
docs/09-DATA-PROTECTION.md sections 1-5 and COMMON-STANDARD.md section 12. Goal: provision https://kasir.latansajogja.co.id exactly as specified,
deploy it when I authorize a release, verify health, and troubleshoot only this application.

Rules for every step:
1. Start read-only. Report the Coolify version; free CPU, RAM and disk; existing project, destination and
   resource names; the server's "Concurrent builds" value; whether https://app.latansajogja.co.id/up answers;
   and any DNS records for kasir.latansajogja.co.id. Then propose a numbered plan and wait for my approval
   before each change.
2. Create or change only resources named kasir-latansa, kasir-latansa-ops, kasir-latansa-net, kasir-latansa-files or
   kasir-db, and the host folders /srv/latansa/kasir/* (and /srv/latansa/shared/locks only if it is missing). Treat everything
   else (Latansa Jogja, legacy applications, their databases, volumes and networks, global Coolify, Traefik,
   firewall and DNS settings) as read-only.
3. Never run docker prune or docker compose down -v; never delete volumes, networks, images or anything under
   /srv/latansa; never drop, truncate, reset, restore over or seed a database, never run migrate:fresh, migrate:refresh,
   migrate:reset, migrate:rollback, db:wipe or db:seed, and never use a destructive command to get past a failed
   migration or deployment; never query or edit business data; never restart Coolify or Traefik; never change the
   firewall, reinstall packages, reboot or restore the whole server; never change DNS beyond the kasir record.
4. Never show secrets in chat. Generate them on the server and store them only as Coolify variables. The migrator
   password and the backup recovery code are mine: I type them myself and you never see or store them.
5. Do not bypass Coolify with raw docker commands. The only host commands allowed are creating the folders of
   section 3 step 6 and reading state. If a step cannot be done through Coolify, stop and give me the exact
   Coolify UI steps instead.
6. One deployment at a time: confirm that neither Kasir Latansa nor Latansa Jogja has a deployment queued or
   running in Coolify before you start one.
7. After every change, check that https://app.latansajogja.co.id/up still answers as before and, once
   deployed, that https://kasir.latansajogja.co.id/up returns 200. If anything degrades, stop and report.

Setup (docs/07-DEPLOYMENT.md section 3, steps 1-10, each after my approval): inventory; destination network
kasir-latansa-net; project kasir-latansa; PostgreSQL 18 resource kasir-db (public access off, 1 vCPU / 768 MB,
initial database kasir); GitHub App source limited to yusufarst/kasir-latansa (I approve the installation on
GitHub); the host folders of step 6 (owner uid/gid 33, mode 0750); the two applications of step 7, kasir-latansa
(base directory /deploy, port 8080, health check /up) and kasir-latansa-ops (base directory /deploy/ops, no domain,
no port, Coolify HTTP health check off), with the volume and host-folder mounts exactly as the table says;
variables from section 4 per application; DNS record after a conflict check; Concurrent builds = 1 (only after
I confirm).

First release (section 3 step 11) and every release (section 5): only when I say the release pull request is
merged. Watch both deployments. For the database roles and kasir:migrate, open the terminal of kasir-latansa-ops
and run exactly the commands of section 3 step 11 or section 5 step 5 while I am present: I type the database
superuser password (first release only) and the migrator password myself. Run kasir:migrate with --expect only
after I confirm that its hash matches the release pull request. Report the health checks and the kasir:integrity
result. For the first release, after /up answers 200, run php artisan kasir:install in the kasir-latansa terminal
with the values I give you and tell me only that the temporary password was shown; I read it myself. Backups,
external copies and restore drills are done by me in the app (Pengaturan - Backup & Pemulihan), not by you.

Troubleshoot: read the logs, report the cause and propose a fix. You may restart only the kasir-latansa and
kasir-latansa-ops applications. Finish every session with a short report: what changed (names only), verification results,
and anything left for me.
```
