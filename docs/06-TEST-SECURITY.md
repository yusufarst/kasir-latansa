# 06 — Tests, security verification and release gate

Status: planning baseline v1.3 (2026-12-05), owner-approved 2026-12-05. The lean layers and mandatory checks are [COMMON-STANDARD §10](../COMMON-STANDARD.md#10-verification-lean). This file is authoritative for Kasir's test scenarios, fixtures, hardware and UX checks, security verification and the release gate. Every scenario ID used in [actions.json](../contracts/actions.json) is defined here; each action's own test IDs are listed there.

## 1. Test levels

| Level | Tool | Runs on | Scope |
|---|---|---|---|
| UT | Pest unit, Vitest | GitHub Actions | Pure logic: money and quantity math, valuation, discount allocation, scanner classifier, quick cash, commit state machine |
| FT | Pest feature tests over HTTP, PostgreSQL 18 service | GitHub Actions | Business rules, authorization, idempotency, concurrency, contracts, operations commands — the main correctness layer |
| E2E | Playwright (Chromium), projects `phone` (360×800, touch) and `desktop` (1280×800), axe, reduced motion | GitHub Actions; E2E-POS-01 also against the built image | Journeys, scanner emulation, recovery, reachability, layout and accessibility (§5) |
| HW | Manual checklist on the real devices | Shop, before go-live | Scanners (COMMON-STANDARD §8), printers, browser settings, installability |
| UXV | Moderated sessions with real staff | Preview Codespace with synthetic data, before go-live | UX targets UXT-01…UXT-10 ([04 §13](04-UI-UX.md#13-ux-acceptance-targets)) |

Nothing runs on the planning laptop or the production VPS: tests execute in a Cloud session or GitHub Actions. Production checks are read-only; no test transactions in production.

## 2. Fixtures and helpers

- **Synthetic data only** (fictional names, no real staff, customer or financial data). `TestCatalogSeeder` builds:
  - outlets `LTS1` (negative stock blocked) and `LTS2` (for scope tests);
  - users per role on LTS1 (`kasir1`, `kasir2`, `admin1` with PIN, `admin_nopin` without a PIN, `owner1` with PIN), `kasir_lts2` on LTS2 only, an inactive user;
  - products: an EAN-13 with a leading zero (`0012345678905`), a pack *Dus* = 24 with its own barcode, a meter item with decimals (plastik sampul) and code-only lookup, a store supply (not sellable), an untracked item, an unpriced item, an inactive item, barcodes `abc123` and `ABC123` on different products;
  - opening stock posted through TB documents so the ledger is consistent;
  - photos generated in the test (solid-colour JPEG, PNG and WebP, one JPEG with an EXIF rotation and a GPS tag, one header claiming more than 24 megapixels, one 6000 × 4000 px photo for the browser shrink), never real photographs.
- **`DemoSeeder`** fills the preview Codespace with the same kind of synthetic data and refuses to run in production (FT-OPS-01).
- **Worked examples are test vectors:** every example in [01 §6](01-PRODUCT.md#6-business-rules) (BR-03, BR-04 A–C, BR-07, BR-09, BR-12, BR-15, BR-16) is asserted exactly.
- **`hidScan(page, code, { gapMs = 8, suffix = 'Enter' })`** dispatches real key events with scanner timing; `humanType` uses ≥ 80 ms gaps (IS-20).
- **Print stub:** replaces `print()` in the hidden iframe, records calls and exposes the receipt HTML.
- **Lost response:** Playwright fetches the commit from the server, then aborts the response to the page, so the server commits while the browser sees a failure (RC-01).
- **Concurrency harness (`tests/Concurrency`, Pest group `concurrency`):** real PostgreSQL 18 contention, never mocks. Each scenario forks worker processes (`pcntl_fork`), each with its own database connection, against a separate database (`kasir_concurrency`, migrated once per run, outside the `RefreshDatabase` transaction so commits are real). Workers line up on a barrier (`pg_advisory_lock` held by the parent and released once all are waiting) so their statements genuinely overlap, then report results over a pipe. After every scenario the invariants are checked: ledger equals balance (`kasir:integrity`), no negative balance where it is prohibited, one record per idempotency key, unique gap-free document numbers, sale totals equal the sum of lines and payments, and no rows from a rolled-back attempt. Small and fast (a handful of workers per scenario); it runs in CI with the other feature tests, never as a load test, never on the VPS or the laptop.

## 3. Unit scenarios

| ID | Asserts |
|---|---|
| UT-MONEY-01 | `Money`/`Qty` parsing and formatting (`1,25` = `1.25`, no thousand separators in input), `mulDiv` HALF_UP, BR-03, BR-04 A–C, BR-12, BR-15 and BR-16 vectors, removal crossing zero ([03 §8](03-DATABASE.md#8-valuation-arithmetic)); browser `money.ts` gives identical results |
| UT-SCAN-01 | Vitest vectors for `lib/scanner.ts` (IS-20), IS-01…IS-18: burst threshold 35 ms (20–80 adjustable), ≥ 4 characters, end by Enter or 100 ms of silence (Enter is the only suffix), double read 250 ms, multiplier `12*`, dialog protection, routing outside inputs |
| UT-CASH-01 | Quick-cash suggestions (smallest multiple strictly above the amount due, max 4) and denomination totals (04 §9.9) |
| UT-TOKENS-01 | `resources/css/tokens.css` equals the shared token table of COMMON-STANDARD §6.3 and the §7 motion tokens, and `resources/css/brand.css` equals the Kasir Latansa (Warm Bronze) column, both parsed from `COMMON-STANDARD.md`; no other stylesheet defines a colour value |
| UT-COMMIT-01 | `useCommit` states: single in-flight request, UUID kept until a definitive answer, 20 s timeout → status check, new UUID only after success or a change-requiring rejection |

## 4. Feature scenarios

| ID | Scenario and expected outcome | Rules |
|---|---|---|
| FT-AUTH-01 | Sign-in by username (case-insensitive), generic failure, 5/min throttle, inactive user refused, logout; forbidden routes return 404; audit `auth.*` | CAP-01, BR-26 |
| FT-AUTH-02 | Temporary password forces `password.required.edit` before any other page; profile name and password change; admin reset ends sessions | CAP-01, CAP-03, BR-24 |
| FT-AUTH-03 | 2FA: password confirmation, enable, confirm, challenge at sign-in, recovery code, disable; menu shown to Owner and Admin Operasional only | D-10 |
| FT-ACL-01 | Matrix of every route × every role from the contracts (allowed, 403 `FORBIDDEN`, or redirect); start page per role (`start_pages`); `admin` and `cashier` never hold `users.manage`, `settings.manage`, `audit.view` or `reports.costing`; flags off remove `pos.discount` and `reports.costing` | R2, R7, contracts |
| FT-ACL-02 | R1 other-outlet records → 404 `NOT_FOUND`, never data; R-VIEW own list vs exact-number access; R2 user and settings routes for the Owner only; R3 self-deactivation and the last active owner; R4 closing another's shift | R1–R4, R-VIEW |
| FT-APPR-01 | PIN rules (6 digits, rejected list); grant creates a single-use 300 s token bound to action, binds, requester and outlet; wrong PIN counts down, 5th locks 15 min; requester, unassigned or unauthorized approver refused; reused, expired or mismatched token → `APPROVAL_INVALID`; all attempts audited | BR-25, R5 |
| FT-SALE-01 | Checkout: cash with change, split QRIS + cash, exact non-cash, amount and percent discounts with allocation, Kasir discount only with a token; snapshots, costs, movements, number format, `business_date` for 00:10 WIB, audit | BR-03–BR-08, BR-15, BR-20, BR-22, INV-02 |
| FT-SALE-02 | Replay returns the same sale (200, `replayed`); different payload → `IDEMPOTENCY_CONFLICT`; parallel duplicates → one sale; `PRICE_CHANGED` lists every differing line and writes nothing; last unit sold by two cashiers → one `INSUFFICIENT_STOCK`; **concurrency harness:** two carts with the same products in opposite order complete without deadlock or with one bounded retry; repeated lines and packs of one product are aggregated before the stock check; simultaneous duplicate requests with one key → one sale and one replay; same key with different data → `IDEMPOTENCY_CONFLICT`; connection lost after commit → the status endpoint reports recorded and the resubmission replays; checkout racing a price update → either the old price committed before the edit or `PRICE_CHANGED`, never a mixed snapshot; checkout racing shift close → the sale is in the closed totals or refused with `SHIFT_COUNTED`/`SHIFT_NOT_OPEN`; sale racing receiving or an issue → balances and moving average equal a serial order; injected failure after the movements → full rollback (no sale, movement, number or key); held balance lock → `BUSY` after `lock_timeout` (5 s per lock wait, never beyond `statement_timeout`); forced deadlock → whole-transaction retry with the same key, one sale; tampered price, discount, total, cost, user, outlet or payment status in the request → ignored or refused, the server's values recorded; unpriced, inactive or not sellable → `PRODUCT_NOT_SELLABLE`; no or counted shift → `SHIFT_NOT_OPEN`/`SHIFT_COUNTED`; held lock → `BUSY`; status endpoint recorded / not recorded / other user's key not found; numbers have no gaps after a rollback | BR-28, INV-09, INV-12 |
| FT-SALE-03 | Void in an open shift by Admin Operasional or with a token: stock back at line cost, excluded from expected cash and reports; closed shift, returned or voided sale → `VOID_NOT_ALLOWED`; idempotent | BR-10, INV-04 |
| FT-RET-01 | Partial then final return with exact amounts and remainder; restock default off for *Rusak*; refund method default; cash refund lowers the initiator's expected cash; `RETURN_EXCEEDS`; Kasir needs a token; sale from a closed shift returnable by exact number | BR-11, BR-12, R-VIEW |
| FT-RET-02 | Concurrent returns of one line never exceed the sold quantity (concurrency harness: two returns of the remaining quantity → one succeeds, one `RETURN_EXCEEDS`; return racing a void → exactly one wins); voided sale → `DOCUMENT_STATE`; untracked line creates no movement; report effects (Retur, HPP only for restocked lines) | INV-03, BR-30 |
| FT-SHIFT-01 | Open with float ≥ 0 prefilled from the previous shift; second open → `SHIFT_ALREADY_OPEN` (also concurrently, concurrency harness); a count racing a checkout or cash movement → expected cash includes exactly the committed ones; cash in/out reasons, note for *Lainnya*, warning (not block) above expected cash | BR-08, BR-09, INV-05 |
| FT-SHIFT-02 | Blind count hides expected cash until submitted; first count kept on recount; resume → OPEN; close needs COUNTED and a note when the difference ≠ 0; BR-09 example gives −5.000; frozen totals; closing another's shift needs `shift.manage` and records `closed_by`; stale shift prompts; CLOSED is immutable | BR-09, R4, INV-06 |
| FT-INV-01 | Receiving with packs and cost per entered unit, last cost, uncosted line valuation, supplier suggestions; issue reasons, negative block with available quantity, value removal incl. crossing zero; TB/BK numbers; ledger equals balance; idempotent; concurrency harness: parallel receipts of one product give the moving average of some serial order with exact integer rounding, parallel issues never drive a prohibited balance negative, numbers unique and gap-free | BR-13–BR-15, BR-17, BR-18, INV-01, INV-11 |
| FT-INV-02 | Count number reserved at start; upsert snapshots system quantity; BR-16 example (10, 9, then 2 sold → 7); uncounted products unchanged; cancel; edits after post/cancel → `DOCUMENT_STATE`; increase valuation; one-line correction (P2) | BR-16, C-06–C-10 |
| FT-PROD-01 | Product code generated `P000123` and unique case-insensitively; barcode rules (leading zeros, case-sensitive, length, uniqueness across products and packs, never another product's code); deactivate instead of delete; categories; catalog version increments; unit fixed after first movement; price change audited old → new; price fields without `products.price` or an approval refused (R6); label print view (P2): quantity 1–200, size, code belongs to the product, Code 128 or EAN-13 output, too-long code refused | BR-19–BR-21, R6, CAP-16 |
| FT-PROD-02 | A product registered without a price from Terima or Hitung is unsellable until priced and appears on Beranda; quick registration modes new, attach and price with permissions or approval; `BARCODE_TAKEN`; pack barcode adds the pack factor; a Kasir-screen registration posts one opening count (SO, system 0, counted = *Jumlah di toko sekarang*) in the same commit, so the following sale leaves the balance at quantity − sold with negative stock blocked | CAP-11, R6, BR-02, BR-32 |
| FT-BRAND-01 | `brand.logo`: serves `lockup` or `mark` from the files volume with nosniff and, for SVG, a sandbox CSP; another variant or a missing file → 404, and the sign-in page and sidebar show the wordmark; no logo file exists in the repository or the image (CI check) | D-10 |
| FT-PHOTO-01 | Product photo: JPG, PNG and WebP accepted by content (a renamed text file or a GIF refused; a PNG named `.jpg` handled as PNG); the 10 MB limit, and the 24-megapixel limit read from the header before decoding; EXIF orientation applied and all metadata removed (no EXIF or GPS in any output); `{sha256}.webp` ≤ 1600 px and the 320 px `-thumb` and 640 px `-card` squares written; replace and remove change `photo_sha256` and write `product.photo_set` or `product.photo_removed`; `products.manage` required; `products.photo` refuses guests, returns 404 for a name outside the hash pattern or a missing file, and sends `nosniff` and `private, max-age=31536000, immutable`; a held processing slot → `BUSY`; `app:prune` deletes files unreferenced for 24 hours and keeps referenced ones; `app:backup-files` builds the rclone command for its bucket paths (process faked) | COMMON-STANDARD §3.7, §12.5 |
| FT-LIST-01 | Product, stock and sales lists: No. on page 2 with 25 rows starts at 26; a filter or sort numbers from 1 in the new order; "Muat lebih banyak" keeps counting; a sort key outside the whitelist falls back to the default; each list keeps the same query count with 5 and 50 rows (`preventLazyLoading` on) | COMMON-STANDARD §3.8, §5.4 |
| FT-IMPORT-01 | XLSX template; XLSX and CSV (comma or semicolon) accepted; preview flags row errors without writing; commit idempotent by preview token; categories created; opening stock as TB *Stok awal (impor)*; size and row limits (P2) | CAP-12 |
| FT-RPT-01 | Fixed dataset reproduces every BR-30 metric; Beranda equals reports; WIB period boundaries; costing figures only with flag and permission; CSV export (P2) prefixes cells starting with `= + - @` to block formula injection | BR-30, R8 |
| FT-RPT-02 | Beranda reconciliation on the fixed dataset for Hari ini, 7 hari and 30 hari, for one outlet and for Semua outlet: Penjualan bersih, Transaksi and Rata-rata equal the summary report; the Metode bayar and Kategori breakdowns each add up to Penjualan bersih; Selisih kas equals the sum of closed-shift differences; each low-stock item equals the Menipis count of that outlet's stock list; comparisons use the baseline of [03 §9](03-DATABASE.md#9-report-sources); voided sales are excluded and listed; a period without sales gives the empty state; the query count stays the same with 10 and 1,000 sales | BR-30, BR-09 |
| FT-SEARCH-01 | `search`: fewer than 2 characters returns no records; at most 5 results per group with the group total; Produk only with `products.view`, Penjualan for Kasir only their own sales or an exact number, Dokumen stok only with `stock.view`; records of outlets outside the user's assignment never appear (R1); an exact number ranks first; `%` and `_` in the query match literally; the throttle answers 429; no response carries cost prices without `reports.costing` | COMMON-STANDARD §5.4, R1 |
| FT-ADMIN-01 | Outlet settings (code read-only after the first document); one cash method that cannot be deactivated; unit decimals locked once used; user rules (username format, temporary password shown once, role/outlet change ends sessions, R2/R3); audit | CAP-03, CAP-55 |
| FT-EDIT-01 | Edit conflicts for each edited record type (users, outlets, payment methods, units, categories, products, stock count lines): a save carrying an old `version` → 409 `STALE_VERSION` naming the other editor, writes nothing, and the form keeps the input; a current `version` saves and increments it | COMMON-STANDARD §3.4 |
| FT-IDEM-01 | Idempotent creates (shift open, stock count start, product, category, unit, payment method, user, approval grant): the same `client_uuid` twice creates one record and returns the first result; the same key with a different payload → 409 `IDEMPOTENCY_CONFLICT`; a definite rejection followed by an edit uses a new key; concurrency harness: parallel requests with one key (product, category, user) → one record, every response the first result; parallel requests with one key and different payloads → one record and `IDEMPOTENCY_CONFLICT` for the others; parallel generated product codes are unique; one barcode claimed by two products at once → one `BARCODE_TAKEN` | COMMON-STANDARD §3.4, CS-04 |
| FT-TX-01 | Transaction helper (docs/03 §5): concurrency harness forces a real deadlock (two workers locking two rows in opposite order) → the victim's whole transaction is retried and both commit; a deadlock still failing after the last attempt and a held lock (`lock_timeout` 5 s) → `BUSY`, the form keeps its input; business-rule failures are not retried; 40001 and 40P01 are detected by SQLSTATE through wrapped exceptions; concurrent edits of one product or user with the same `version` → one saves, the other `STALE_VERSION`; an edit does not block a foreign-key insert referencing the row; an injected failure leaves no row, key or audit entry behind and the key stays usable | docs/03 §5 |
| FT-AUDIT-01 | Each BR-26 event writes its catalog entry ([03 §13](03-DATABASE.md#13-audit-event-catalog)); UPDATE, DELETE and TRUNCATE on append-only tables fail; no `password`, `pin`, `token` or secret values in `data` or logs; viewer filters and paging; `audit.view` required | BR-26, INV-10 |
| FT-CONTRACT-01 | `route:list` equals `actions.json` routes (name, method, path, permission string); forbidden routes absent; all permission keys exist; the `Permission` enum equals `permissions.json`; every screen has a page component; every error code thrown exists in `errors`; every test ID named in `actions.json` exists as a test, otherwise CI fails; every `client:` handler is registered in the front end (Vitest part) | Contracts |
| FT-OPS-01 | `kasir:install` twice creates nothing new and never prints an existing password; `kasir:integrity` passes on fixtures and exits 1 on a corrupted balance; `/up` 200; `/version` returns only the SHA; maintenance → `MAINTENANCE` JSON for commits; security headers present; migrations run from empty and re-run as no-op; `DemoSeeder` refuses production; `kasir:numbering-floor` raises a counter, never lowers it and audits `numbering.raised`, and its `product-code` form moves `product_code_seq` forward by 1,000; `kasir:integrity` fails when a photo file is missing | 03 §7, §10–§11, 02 §5 |

## 5. End-to-end scenarios

| ID | Journey (Playwright `desktop` project; **(both)** = also `phone`) |
|---|---|
| E2E-AUTH-01 | **(both)** Sign in, forced password change, session expiry → sign in again with cart restored (RC-03), logout |
| E2E-ROLE-01 | **(both)** Each role sees only its menu, sub-items and start page; the canvas frame with the icon rail from 768 px and the sidebar with groups from 1280 px; top app bar and drawer below 768 px (the menu button only on screens without bottom navigation, the logo instead of the title on the bottom navigation's destinations, the account menu at the foot of the drawer); bottom navigation per role on phones, hidden on task screens; skip link and keyboard-only navigation; account menu; error pages. Start pages: `owner1` the executive Beranda, `admin1` the operational Beranda, `kasir1` Kasir; outside the Kasir screen the shift chip shows only with an own open shift |
| E2E-CMDK-01 | **(both)** Pencarian Cepat: Ctrl+K and ⌘K open it, but not inside a dialog or a focused scan field; the sidebar **Cari…** trigger and the phone search button open it (a full-screen sheet on the phone viewport); arrow keys, Enter and Esc; focus returns to the trigger or the scan field; groups follow the role (Kasir sees no products and no stock documents); a record opens its page; *Lihat semua di Produk* opens the product list with the query; the no-result text; no action in the palette commits anything |
| E2E-POS-01 | **(both)** Open shift → `hidScan` three items → quantity edit, increase, decrease, remove with undo → pay cash with quick cash → change shown → receipt printed (stub) → next sale; F9 and search pick |
| E2E-POS-02 | Scanner robustness: burst vs typing, Enter suffix and the 100 ms silence end, double read ignored, scan during a dialog never commits (IS-15), scan outside inputs routed, `Ctrl+Enter` commits, Enter right after a burst is ignored, multiplier `12*`, F2, Esc |
| E2E-POS-03 | Kasir discount through the approval dialog (wrong PIN, attempts left, lock message); split payment add and remove |
| E2E-POS-04 | Lost response → "sudah tercatat", no duplicate; reload during checkout → pending re-check; double click → one sale; second tab takeover (P2) |
| E2E-POS-05 | Unknown barcode → register with *Jumlah di toko sekarang* (Admin Operasional direct, Kasir with approval) → line added and the opening count listed in Riwayat dokumen; attach to an existing product; unpriced → fill price; dismiss |
| E2E-POS-06 | **(both)** Catalog grid: category chips filter; a tap on a card adds a line with sound and highlight and shows the in-cart quantity; a product without a photo shows the placeholder; a sold-out card is disabled while the outlet blocks negative stock; on phones the cart bar opens the cart sheet (focus trapped, Esc closes) and **Bayar** works from the bar; images keep their size while loading (no layout shift) |
| E2E-SALES-01 | Scan a receipt number (R-VIEW), reprint SALINAN, partial return with approval and its receipt, void in an open shift, shift tab |
| E2E-SHIFT-01 | Cash in and out, close with denominations → blind count → difference note → recap print → logout or new shift; resume and recount |
| E2E-INV-01 | **(both)** Receive 10 lines by scanner incl. a pack and a quick-registered barcode with the price left empty; draft survives reload; discard; issue with reason; documents list |
| E2E-INV-02 | **(both)** Count by scanning while a sale happens through the API; review shows the effect on the current balance; Admin Operasional posts the adjustment |
| E2E-PROD-01 | **(both)** Product add/edit with a photo (**Ambil foto** only on the phone viewport, with `capture="environment"`; pick, preview, replace, **Batalkan foto baru**, remove and **Urungkan hapus**; a wrong type refused; a 6000 × 4000 px photo shrunk in the browser to at most 2400 px and saved), barcodes, packs, "Simpan & tambah lagi", deactivate; product list No. column, thumbnails and sort; print labels (P2) |
| E2E-RPT-01 | **(both)** Beranda: period presets, the KPI strip with comparisons, the trend chart's tooltip and its table alternative, the loading skeleton and the empty state; every figure and attention item opens the matching page with the same numbers; reports period, tabs and print |
| E2E-OPS-01 | **(both)** Operational Beranda for `admin1`: each work queue count equals its filtered list, empty queues are left out and the all-done state shows, quick actions open their pages, latest stock documents open; no KPI strip, trend chart or sales mix is rendered |
| E2E-ADMIN-01 | Outlet settings, payment methods, units; create user (copy temporary password), reset, deactivate; setup checklist (P2) |
| E2E-DEVICE-01 | Device page: scanner diagnostics, sound toggle, paper width, test receipt |
| E2E-UI-01 | **(both)** Per role: a reachability crawler opens every navigation entry and sub-item, and every visible control on key screens maps to a contract action (no dead controls). Layout at 360×800: no horizontal page scroll, primary action visible, touch targets ≥ 44 px, inputs 16 px. axe: no serious or critical violation on key pages. Writes the screenshot pack of key screens at both viewports (kept 7 days) |

## 6. Hardware checklist (real devices, before go-live)

Each item records device, browser version, result and date in the go-live checklist; a failure blocks readiness claims for that device. HW-01 and HW-02 are defined in [COMMON-STANDARD §8](../COMMON-STANDARD.md#8-barcode-scanning). Kasir runs HW-01 on the counter device (each scan adds one correct line) and HW-02 on the storeroom phone or tablet with receive and count lines. HW-01's app-printed label comes from PR-07; if CAP-16 is cut, the receipt code (PR-02) replaces it, or the item is recorded as not applicable when that is cut too.

| ID | Check | Pass when |
|---|---|---|
| HW-03 | Thermal printer 58 and 80 mm through browser print: sale, SALINAN reprint, return receipt, shift recap, test receipt; out of paper → *Cetak ulang*; receipt code and product labels (P2) scan back | Layout fits 32/48 characters, nothing cut off, totals legible |
| HW-04 | Counter resilience: Wi-Fi off during checkout, browser restart, device sleep | Cart and pending checkout recover (RC-01, RC-04) without duplicates |
| HW-05 | Chrome print setup: thermal printer default, margins none, scale 100 %, headers and footers off; optional Windows kiosk-printing shortcut for one-click printing | One click prints once; settings persist after restart |
| HW-06 | Install the app from Chrome on the counter device and a phone | Icon opens the role start page; the app updates after a release |

## 7. UX validation (UXV)

Before go-live, run short moderated sessions with at least one real cashier and one stock operator who have not used the app, in the preview Codespace with synthetic data ([COMMON-STANDARD §12.6](../COMMON-STANDARD.md#126-preview-environment); [07 §9](07-DEPLOYMENT.md#9-go-live-sequence)). Measure against UXT-01…UXT-10; note where people hesitate or err. Pass: every target met, or each miss triaged (fixed, or accepted by the owner with a reason). Observe the first trading day and log issues. Simulated walkthroughs in 04 are not user testing.

## 8. Security verification

Controls are defined in [COMMON-STANDARD §11](../COMMON-STANDARD.md#11-security-baseline) and [02 §5](02-ARCHITECTURE.md#5-security-specifics); this table says how each is proven.

| ID | Control | Verified by |
|---|---|---|
| SEC-01 | HTTPS, HTTP → HTTPS redirect, HSTS, valid certificate | G-07 smoke |
| SEC-02 | Session cookie name and flags; host-only | G-07 smoke (response headers) |
| SEC-03 | Login throttle, generic errors, inactive refusal | FT-AUTH-01 |
| SEC-04 | Authorization and outlet scope | FT-ACL-01, FT-ACL-02, FT-CONTRACT-01 |
| SEC-05 | CSRF on every state change | FT-OPS-01 (POST without token → 419) |
| SEC-06 | Debug off, generic errors with reference | FT-OPS-01, G-07 smoke |
| SEC-07 | Approvals and PIN lock | FT-APPR-01 |
| SEC-08 | Audit trail, append-only, no secrets | FT-AUDIT-01 |
| SEC-09 | Secrets never in Git | G-04 |
| SEC-10 | Vulnerable dependencies | G-03 |
| SEC-11 | No public database port; isolated network | G-09 |
| SEC-12 | Backups restorable | G-10 |
| SEC-13 | Uploads: type by content, size and pixel limits, re-encoding without metadata, private serving with `nosniff` | FT-PHOTO-01 |

## 9. Release gate

Material failures block the release; deadline pressure never waives G-01 to G-10.

| Gate | Check | How |
|---|---|---|
| G-01 | Lint (Pint, ESLint, Prettier), TypeScript check, Vitest, Pest, production build | CI on the release commit |
| G-02 | Playwright E2E on `phone` and `desktop` (§5), and E2E-POS-01 against the built image | CI and image smoke |
| G-03 | `composer audit` and `npm audit --audit-level=high` clean, or each finding assessed in the release PR | CI |
| G-04 | Gitleaks on the change and full history (also before the first publication) | CI |
| G-05 | FT-CONTRACT-01 green; no P1 action missing; P2 cuts listed in the release notes | CI + release PR |
| G-06 | Migrations are expand-only; backup taken just before a release with migrations; `kasir:integrity --snapshot` equal before and after a data-changing migration | Release PR checklist |
| G-07 | After deploy: `/version` = release SHA, `/up` 200, sign-in page renders, TLS ≥ 14 days, redirect and cookie flags, `kasir:integrity` passed in the deploy log | Smoke workflow + deploy log |
| G-08 | Latansa Jogja responds as at baseline before and after the release | Smoke workflow; checked by the operator before merging |
| G-09 | No database port reachable from the internet; resource limits set; Coolify Concurrent builds = 1 | Setup checklist ([07](07-DEPLOYMENT.md)), re-checked when settings change |
| G-10 | Latest database and file backups < 26 h old; restore drill of both into isolated temporary locations passed, including the photo-file check (before go-live, then monthly) | Operator with evidence |
| G-11 | Go-live only: HW-01…HW-06 passed on the real devices; UXV done or triaged; performance targets of [COMMON-STANDARD §3.8](../COMMON-STANDARD.md#38-performance) checked by hand | Go-live checklist |
| G-12 | Release PR merged only on owner authorization (the owner merges it or tells the agent to), after the notes and gate results are read | GitHub |
