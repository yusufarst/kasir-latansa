# 02 — Architecture

Status: planning baseline v1.3 (2026-12-05), owner-approved 2026-12-05.

The shared stack, versions, patterns, security baseline and platform rules are in [COMMON-STANDARD](../COMMON-STANDARD.md); Kasir Latansa conforms to 1.4.1. This file owns Kasir's own:
- technical choices;
- code structure;
- request handling;
- runtime budget;
- quality targets.

Related documents: data rules [03](03-DATABASE.md), deployment [07](07-DEPLOYMENT.md). Exact versions are locked at VS0 ([08](08-EXECUTION.md)).

## 1. Stack decisions

The stack and versions are [COMMON-STANDARD §2](../COMMON-STANDARD.md#2-stack-and-versions). Kasir-specific choices:

| Concern | Choice | Why |
|---|---|---|
| Sign-in | Username (no e-mail field); TOTP 2FA, required for the Owner (`KASIR_OWNER_2FA`, `EnsureOwnerTwoFactor`) and optional for other roles (D-10) | Shop staff often have no work e-mail |
| Authorization | Middleware and policies driven by [permissions.json](../contracts/permissions.json); feature flags remove permissions (R7); outlet scope (R1) | One contract, enforced on the server |
| Commits | JSON command endpoints through `useCommit()` for the checkout family ([COMMON-STANDARD §14](../COMMON-STANDARD.md#14-extensions-register)) | Counter networks drop; a retry must never duplicate a sale |
| Catalog | Client cache in memory and `localStorage`, with an ETag that is a digest of the response content (VS16-A) | Scan feedback ≤ 100 ms without the network |
| Product photos | One photo per product ([COMMON-STANDARD §3.7](../COMMON-STANDARD.md#37-files-and-product-photos)): browser pre-shrink on a canvas, then `intervention/image` on `gd` writes `products/{sha256}.webp` (≤ 1600 px), `-thumb.webp` (320 px square) and Kasir's `-card.webp` (640 px square, COMMON-STANDARD §14) to the private files volume | The POS grid and the lists show photos; the card variant keeps the grid sharp on 2–3× screens |
| Background work | No queue worker: `QUEUE_CONNECTION=sync`. One Coolify scheduled task runs `schedule:run` every minute for `app:backup-files` (03:30 WIB) and `app:prune` (04:00 WIB); Coolify schedules the database backups | Photos need a nightly off-server copy and cleanup; reports stay live queries |
| Printing | Thermal receipts and barcode labels (P2) as Blade print views in a hidden iframe ([COMMON-STANDARD §9](../COMMON-STANDARD.md#9-printing-and-documents)) | Works with any OS-installed printer; no SDK |
| Spreadsheets | `spatie/simple-excel`: product import from CSV or XLSX (P2), report export as CSV (P2) | The owner's product list is in Excel |
| Sound | Web Audio API tones, no audio files | Scan confirmation without assets |

**Rejected or deferred.** Kasir-specific reasons only; the shared "not used" list is in COMMON-STANDARD §2.

| Alternative | Decision and reason |
|---|---|
| Livewire or Filament admin | Rejected: the scanner-first cart needs precise client-side key handling and local persistence |
| Offline-first selling with sync | OUT (CAP-31): stock and money conflicts; short outages are handled by idempotent retry |
| Valkey, queue worker | Deferred (CAP-60): there are no background jobs, and it would add a service on the shared VPS; the only scheduled work is the file backup and pruning above |
| Object storage or a CDN for photos | Rejected: Rp0 and one VPS; the private files volume plus the nightly off-server copy is enough at shop scale |
| Content-Security-Policy with nonces | NEXT hardening: React escapes output and no user HTML is rendered; the other security headers ship now |
| Camera scanning | NEXT (CAP-48): HID scanners are faster and need no camera permission |

## 2. Code structure

Laravel conventions with a thin domain layer, and one class per commit transaction from [03 §5](03-DATABASE.md#5-commit-transactions-and-locking).

```text
app/
  Actions/            Checkout, VoidSale, RecordReturn, ReceiveStock, IssueStock, StartCount, UpsertCountLine,
                      PostCount, CancelCount, CorrectStock, RecordCashMovement, OpenShift, CountShift,
                      ResumeShift, CloseShift, SaveProduct, QuickRegister, ImportProducts, GrantApproval
  Services/           StockLedger (locks, movements, BR-15 valuation), Approvals (tokens, PIN rules),
                      Idempotency (claim, replay), DocumentNumbers, Audit, CatalogVersion, Barcodes (picqer),
                      ProductPhotos (COMMON-STANDARD §3.7: type by content, header megapixels, orientation,
                      metadata strip, variants, processing slot)
  Enums/              Permission (mirrors permissions.json; FT-CONTRACT-01 checks they are equal; the app does not
                      read the JSON at runtime)
  Support/            Money, Qty (brick/math), BusinessTime (WIB), Permissions (Permission enum + flags),
                      ApiError (error codes from actions.json)
  Http/Controllers/   one controller per route group in actions.json (Pos, Checkout, Shift, ShiftClose,
                      CashMovement, Sale, SaleVoid, SaleReturn, Stock*, Product*, ProductLabel, ProductPhoto,
                      Category, Report, Dashboard, Catalog, Approval, Admin/*, Settings/*, Auth/RequiredPassword,
                      Landing, Version)
  Http/Middleware/    ResolveOutlet (R1), RequirePermission (perm strings a|b, a+b, approval:x),
                      EnsureActiveUser, EnsurePasswordChanged, RequestId, SecurityHeaders
  Policies/           Shift (R4), Sale (R-VIEW), User (R2, R3), StockDocument (R1)
  Console/Commands/   KasirInstall, KasirIntegrity, KasirNumberingFloor (after a restore, 03 §7),
                      BackupFiles (app:backup-files), PruneFiles (app:prune)
routes/console.php    schedule: app:backup-files 03:30 WIB, app:prune 04:00 WIB (COMMON-STANDARD §12.5)
resources/css/        tokens.css (shared, COMMON-STANDARD §6.3, §7), brand.css (Warm Bronze, §6.3), app.css
resources/js/
  pages/              one page per SCR-* screen (04 §6)
  components/kasir/   ScanField, CatalogGrid, ProductCard, CategoryChips, CartLine, CartSheet, QtyStepper,
                      MoneyInput, QuickCash, PaymentDialog, ApprovalDialog, DenominationCounter, UndoToast,
                      StatusBanner, PrintFrame, ShiftChip
  components/app/     AppShell (sidebar groups, drawer, bottom navigation), ResponsiveDialog, ActionBar,
                      DataList (No. column, sort headers), ListState, ProductPhoto, PhotoField
  lib/                scanner.ts (COMMON-STANDARD §8; Kasir results 04 §9.1), commit.ts (COMMON-STANDARD CS rules, RC-01),
                      money.ts, qty.ts, format.ts, catalog.ts (04 §9.9), storage.ts (local keys), sound.ts,
                      print.ts, errors.ts (actions.json messages), image.ts (canvas pre-shrink)
resources/views/print/  receipt, return receipt, shift recap, test receipt (58 and 80 mm), labels (P2)
contracts/            actions.json (read by the app), permissions.json (mirrored by the Permission enum); both checked by FT-CONTRACT-01
deploy/Dockerfile     single FROM line pinning the released image digest (07)
.devcontainer/        preview environment (COMMON-STANDARD §12.6)
```

**Layer rules:**
- Controllers validate with Form Requests and delegate.
- Actions own the transaction.
- Services hold shared domain logic.
- Models stay thin.
- No repositories, events or interfaces unless a second implementation exists.

## 3. Request handling

- **Two request styles** ([COMMON-STANDARD §3.3](../COMMON-STANDARD.md#33-requests-and-responses)).
  - Navigation and CRUD forms use Inertia (`useForm`, server validation errors).
  - Some commits need idempotency and recovery. They are JSON requests through `useCommit()`, with an in-flight lock, a `client_uuid`, a 20-second client timeout and then the RC-01 status check ([04 §9.5](04-UI-UX.md#95-recovery)). They are:
    - checkout, void and return;
    - receive and issue;
    - count lines and posting;
    - cash movements, shift count and close;
    - approvals and quick registration.
- **Creates and edits.** Creates carry an idempotent `client_uuid` created at the first activation (CS-04); edits of shared records carry the `version` they loaded, and a stale save returns 409 `STALE_VERSION` ([COMMON-STANDARD §3.4](../COMMON-STANDARD.md#34-idempotency-concurrency-and-numbering)).
- **Photo upload.**
  - The product form sends the photo with its other fields. Inertia turns the request into multipart; an update goes as `POST` with `_method=put` (Laravel method spoofing).
  - `SaveProduct` validates the type by content and the size, and reads the dimensions from the header (`getimagesize`), refusing more than 24 megapixels before anything is decoded.
  - Processing runs inside the request under one slot (`Cache::lock('product-photo')`, wait up to 10 s, else 503 `BUSY`), so only one image is decoded at a time within the PHP memory limit.
  - The files are written before the transaction commits and named by their hash; a failed save leaves only unreferenced files, which `app:prune` removes.
- **Error envelope.**
  - HTTP status plus the Indonesian message from the `errors` map in [actions.json](../contracts/actions.json), for example `PRICE_CHANGED`, `INSUFFICIENT_STOCK` or `BUSY`.
  - Successful commits return `201` with the record summary and the catalog version; replays return `200` with `replayed: true`.
- **Permissions.**
  - Route middleware applies each route's `perm` string exactly as written in the contract.
  - `approval:x` lets a requester through; the Action then requires a valid token (`APPROVAL_REQUIRED` otherwise).
  - Policies add record rules (R1–R6, R-VIEW).
  - Shared Inertia props carry the user's effective permissions, flags, current outlet and shift state, so the UI hides what the server would refuse.
- **Outlet.** The current outlet lives in the session, is validated on every request against the user's assignments (R1) and defaults to the only outlet.
- **Time.**
  - The app and database run in UTC.
  - `BusinessTime` derives WIB dates for `business_date` and display.
  - The browser formats with `Intl` (`id-ID`, `Asia/Jakarta`); times come from `Intl.DateTimeFormat('id-ID', …).formatToParts` joined with a colon (`14:35`), because `id-ID` alone writes `14.35`.
- **Timeouts:**
  - client 20 s;
  - PHP `max_execution_time` 30 s;
  - per transaction, `lock_timeout` 5 s and `statement_timeout` 15 s ([03 §5](03-DATABASE.md#5-commit-transactions-and-locking)).

## 4. Front-end rules

- **Catalog.**
  - `catalog.index` returns a compact product list: code, name, unit, decimals flag, price, sellable/active/track flags, and barcodes with pack factors.
  - Its ETag is a digest (xxh128) of exactly the content it serves for the outlet (VS16-A, replacing the KSR-06 "latest stock movement" mark of VS15): the list carries each product's stock, so a refresh after a sale, receipt or correction never gets a stale copy from the browser cache. A counter such as the highest movement id was not safe, because ids are taken at insert, not at commit (a lower id can commit later), and a restore lets an id come back with other stock. The catalog query therefore runs on every request; a 304 saves the transfer and the client's parse, not the query.
  - The client keeps the list in memory and in `localStorage` (`kasir.catalog.v1`). It refreshes on focus after 2 minutes, after each sale and on a lookup miss (04 §9.9).
  - Scan-to-line never waits for the network.
  - Each product also carries its category and `photo` (the hash or null) for the POS catalog grid; the images themselves load lazily from `products.photo`.
- **Lists.**
  - Filtering, sorting and pagination run on the server with indexes for their keys ([COMMON-STANDARD §3.8](../COMMON-STANDARD.md#38-performance)).
  - The **No.** column is the paginator's `from` plus the row index, so it follows every filter, sort and page (§5.4).
- **Product photos.**
  - `image.ts` decodes the picked or captured file (the browser applies the EXIF orientation), draws it on a white canvas with the long edge at most 2400 px and encodes JPEG at quality 0.85, so a large phone photo is accepted; the preview shows at once from an object URL. A file the browser cannot decode is sent unchanged only when it is at most 10 MB (COMMON-STANDARD §3.7).
  - `ProductPhoto` renders the thumb, card or full variant at a fixed width and height with `loading="lazy"`, and the placeholder when there is no photo or the image fails to load.
- **Local state.** Keys `kasir.device.v1`, `kasir.cart.v1.{user}.{outlet}`, `kasir.draft.{type}.v1.{user}.{outlet}`. Pending commits keep their `client_uuid` until resolved (RC-04).
- **Money in the browser.**
  - Uses `BigInt` for multiplication and allocation.
  - Mirrors the server formulas only for display; the server recomputes everything.
- **Printing.**
  - `print.ts` loads the Blade view into a hidden same-origin iframe and calls `print()`.
  - Focus returns to the scan field afterwards (04 §9.8).
- **Action markers.**
  - Every visible control carries `data-action="<ID>"` with its ID from [actions.json](../contracts/actions.json).
  - E2E-UI-01 fails on an unmarked control, an unknown ID, or a control shown to a role the action's permission excludes, so no dead control can ship.
- **Design system:**
  - Tokens, Inter and motion from [COMMON-STANDARD §6–§7](../COMMON-STANDARD.md#6-visual-design-system).
  - Light theme only; the starter kit's appearance switch and external font link are removed.
  - No third-party requests at runtime.
- **Installable app (CAP-58, P2).**
  - A web app manifest and icons (D-10); no offline caching.
  - `public/manifest.webmanifest` and `public/icons/*`: the icon is the generic letter mark K on the primary derived from `favicon.svg` (docs/04 logo rule); the private `brand.logo` is never used for it. The button **Pasang aplikasi** (DEV-INSTALL) shows only while the browser fires `beforeinstallprompt`, which `lib/pwa-install.ts` captures at start-up.
  - A service worker is added only if HW-06 shows the target Chrome needs one to install.

## 5. Security specifics

The baseline is [COMMON-STANDARD §4 and §11](../COMMON-STANDARD.md#11-security-baseline). Kasir-specific controls:

| Control | Implementation |
|---|---|
| Sessions | Cookie `kasir_latansa_session`, idle lifetime 240 min; "Ingat saya" lasts 30 days; sessions and remember tokens are revoked on deactivation, reset and role change; the session payload is encrypted (`SESSION_ENCRYPT=true` by default) and secrets (passwords, PIN, approval tokens, recovery and two-factor codes) are never flashed back as old input (KASIR-DEF-010) |
| Sign-in | Username + password; 5 attempts per minute per username + IP and 20 per address over every username; the lookup and the limiter use one normalised name, and a name outside the username alphabet is never looked up (KSR-19); failed sign-ins audited. Password confirmation: 5 tries a minute per account and 20 per address (KASIR-NEW-07) |
| Approvals | 6-digit PIN, hashed; 5 failures lock it for 15 minutes; tokens are hashed, single-use, valid 300 s and bound to the action, requester and outlet (BR-25) |
| Authorization | `FT-ACL-01/02` exercise every role against every route; outlet scope R1. Middleware priority keeps Laravel's list and puts the active-user, password-change, outlet and permission checks right after authentication, before the throttle and route-model binding: a missing record answers a guest or a refused role like an existing one (KASIR-DEF-011) |
| Input | Form Requests with the limits of [03 §12](03-DATABASE.md#12-limits); import files are parsed server-side and never stored permanently |
| Photos | Upload needs `products.manage`; type by content, ≤ 10 MB, ≤ 24 MP from the header; every photo is re-encoded to WebP without metadata, so uploaded bytes are never served; `ProductPhotoController` serves only hash-pattern names from the private volume to signed-in users, with `nosniff` and private immutable caching |
| Errors | Generic messages with a short request reference (RC-07) |
| Proxies | `TRUSTED_PROXIES` is the subnet of the network shared with the Coolify proxy, never `*` |

## 6. Runtime topology

```mermaid
flowchart LR
  U["Browser: Owner, Admin Operasional, Kasir"] -->|HTTPS kasir.latansajogja.co.id| T["Traefik on the shared VPS"]
  T --> A["kasir-latansa app container<br/>fpm-nginx, port 8080"]
  A -->|kasir-latansa-net only| D[("kasir-latansa PostgreSQL 18")]
  D --> B["Coolify scheduled backups<br/>local, plus off-server per D-09"]
  A --> F[("kasir-latansa-files volume<br/>product photos")]
  F --> FB["app:backup-files 03:30 WIB<br/>rclone to the off-server bucket"]
  G["GitHub Actions"] -->|image by digest| R["GHCR"]
  R -->|pulled on release| A
  T -.->|other hostnames, untouched| S["Latansa Jogja and legacy services"]
```

- **Layout** ([COMMON-STANDARD §12.3](../COMMON-STANDARD.md#123-production-layout-per-app-on-the-existing-coolify)):
  - Coolify project `kasir-latansa` on the destination network `kasir-latansa-net`.
  - The application and its own PostgreSQL 18 resource.
  - The named volume `kasir-latansa-files` at `/var/www/html/storage/app/private`, and one scheduled task running `php artisan schedule:run` every minute.
  - No published database port and no shared cache.
- **Health:**
  - `/up` is the container health check and the rolling-update gate.
  - `/version` returns the build SHA only.
- **Starting budget.** Confirmed against the live inventory before release (B-03), within the shared rule of COMMON-STANDARD §12.8:
  - app: 1 vCPU / 768 MB, PHP-FPM `pm.max_children` 8, `memory_limit` 256 MB;
  - database: 1 vCPU / 768 MB, default `max_connections` (100, far above 8 workers).
  - The image defaults are larger, so the app sets `PHP_FPM_PM_MAX_CHILDREN=8`, `PHP_MEMORY_LIMIT=256M`, `PHP_MAX_EXECUTION_TIME=30`, `PHP_UPLOAD_MAX_FILE_SIZE=10M`, `PHP_POST_MAX_SIZE=12M` and `NGINX_CLIENT_MAX_BODY_SIZE=12M` ([07 §4](07-DEPLOYMENT.md#4-environment-variables-names-only)).
- **Migrations** never run on container start: the image only builds caches. Production migrations run through `kasir:migrate` after the owner authorizes them and a verified backup exists ([09 §5](09-DATA-PROTECTION.md#5-schema-changes)). Traefik switches traffic only to a healthy container ([07](07-DEPLOYMENT.md)).

## 7. Shared platform rules

[COMMON-STANDARD](../COMMON-STANDARD.md) defines:
- isolation, images and probes;
- the release mechanism and shared deployment lock;
- server guardrails and the Hostinger Agent rules;
- names (§1, §12).

Kasir's names are in its §12.9.

## 8. Quality targets

| Target | Value |
|---|---|
| Scan to visible cart line | < 100 ms on a mid-range tablet (client-side catalog) |
| Checkout round trip | p95 < 1 s on the production server |
| Kasir page load | Usable < 2 s on a typical shop connection after the first visit |
| Lists and Beranda | Usable < 2 s on a mid-range phone over 4G; key lists keep a fixed query count (feature tests) |
| JavaScript for the first page load | ≤ 250 kB gzipped (COMMON-STANDARD §3.8) |
| Photo save | < 3 s for a pre-shrunk photo over 4G |
| Catalog payload | < 1 MB compressed at 5,000 products including photo references (A-4); server search fallback beyond that |
| Availability | Rolling deploys without downtime; planned maintenance outside opening hours |
