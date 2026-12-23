# 01 — Product: users, scope, business rules, decisions

Status: planning baseline v1.3 (2026-12-05). **Owner-approved 2026-12-05**, with the decisions marked in section 7. This file is the single source for users, scope, business rules and owner decisions. Journeys and screens: [04-UI-UX.md](04-UI-UX.md). Execution order and cuts: [08-EXECUTION.md](08-EXECUTION.md). Rules shared with Latansa Jogja: [COMMON-STANDARD.md](../COMMON-STANDARD.md).

Evidence tags: **[M]** V4 master instruction · **[H]** historical BantuKasir requirement notes (private, planning prompts only — no code, schema or data) · **[I]** proposal from this UX analysis · **[A]** assumption to validate.

## 1. Context and evidence

- Kasir Latansa (formerly BantuKasir) is the point-of-sale and inventory web app of CV Latansa Jogjakarta, served at `https://kasir.latansajogja.co.id`. Indonesian UI, IDR, Asia/Jakarta business time, mobile-first with tablet/desktop cashier use. [M]
- Supplied evidence: historical requirement prompts listing roles, product fields, POS, stock, reports and audit events [H]; company logos; historical VPS reports. **Not supplied:** legacy source code, schema or data, current-process documents, Excel templates, scanner/printer models, sample transactions.
- Consequences: **clean start** (no migration) unless the owner says otherwise (D-07); current workflows are inferred and tagged [A]; the business is ATK retail (Alat Tulis Kantor: paper, writing tools, files, ink and office supplies; owner's visual revision, 2026-12-04), while tax status and costing policy are owner decisions (section 7), not assumptions built into the code.

## 2. Users and pain points

| ID | Persona (role) | Device and place | Top jobs and frequency | Likely pain points [A] | Design response |
|---|---|---|---|---|---|
| P-1 | Kasir (`cashier`) — first-time, non-technical | Tablet or PC at the counter, USB HID scanner, 58/80 mm thermal printer | Sell (constant), open/close shift (daily), reprint (occasional) | Many menus, slow product search, unsure whether a scan worked, change-counting mistakes, double charge on bad network, fear of "breaking" things, needs someone else for every exception | One screen to sell, scan = add, big totals and change, quick-cash buttons, undo instead of confirm, idempotent retry, on-the-spot approval |
| P-2 | Admin Operasional (`admin`) | Phone or tablet with a Bluetooth or USB scanner in the storeroom; the counter device when covering; desktop for catalog work | Receive and issue goods (daily), count stock (weekly), maintain products, photos, barcodes and prices, approve voids, returns and discounts, check shifts | Typing long lists, box vs piece confusion, item not registered, losing progress when interrupted, double entry paper → app, walking to the counter to approve, repetitive catalog setup | Operational Beranda with work queues and next actions, scan-to-line, packs (Dus = 24), register unknown barcodes in place, auto-saved drafts, counting that stays correct while the shop sells, PIN approval on the cashier's screen, product form with smart defaults, CSV or Excel import (D-07) |
| P-3 | Owner (`owner`) | Phone (mostly), desktop | Daily sales and cash check, shortages, low stock, best sellers, profit (if costing approved), fraud signals; users and settings | Vanity dashboards, numbers that do not reconcile, no visibility of voids and cash differences | Executive "Today" Beranda with drill-down, blind cash count, audit trail, reports with exact definitions (BR-30), temporary passwords |

These are the only roles (owner's final correction, 2026-12-05): warehouse work, approvals and shift supervision belong to Admin Operasional, with least privilege, so users, settings, the audit log and cost and profit figures stay with the Owner ([permissions.json](../contracts/permissions.json) R2). UI labels are exactly **Owner**, **Admin Operasional** and **Kasir**.

## 3. Product principles

1. **Selling never waits for the back office.** The fast path is scan → pay → next scan; everything else is progressively disclosed.
2. **Scan adds, people commit.** A scanner can never complete a sale or post stock; commits need an explicit pointer action or `Ctrl+Enter` ([04 §9.2](04-UI-UX.md#92-commit-safety)).
3. **Every money or stock change is explicit, atomic, idempotent and audited**; corrections are new documents (void, return, count), never edits of history.
4. **Recover, don't punish:** undo for harmless removals, auto-saved drafts, safe retry after network errors, clear next step on every error.
5. **Numbers you can trust:** snapshots on every sale line, ledger-backed stock, blind cash count, integrity checks, report metrics defined once (BR-30).
6. **One obvious place per job:** a start page per role (the Owner's executive Beranda, the Admin Operasional's operational Beranda, the Kasir screen) and at most seven top-level menu items; nothing unbuilt is shown.

## 4. Capability inventory and classification

Classes: **MUST-P1** core, never cut · **MUST-P2** in the release unless the deadline forces a reported cut (cut order in [08 §5](08-EXECUTION.md#5-scope-cut-order)) · **NEXT** after go-live · **OUT** not planned · **DECISION** owner answer needed (build default in section 7). Effort: S ≤ 2 h, M ≤ 5 h, L > 5 h.

| ID | Capability | Class | Value / frequency | Effort | Source | Notes |
|---|---|---|---|---|---|---|
| CAP-01 | Username login/logout, login rate limit, forced password change at first login | MUST-P1 | High / daily | S | H, M | Email password reset replaced by an Owner reset (no mail service, Rp0) |
| CAP-02 | Three fixed roles (Owner, Admin Operasional, Kasir), permission contract, outlet-scoped data | MUST-P1 | High | M | H | [contracts/permissions.json](../contracts/permissions.json) is authoritative |
| CAP-03 | User management by the Owner: create, temporary password shown once, reset, deactivate, outlet assignment | MUST-P1 | Medium / weekly | S | H | |
| CAP-04 | On-the-spot approval with the PIN of an Admin Operasional or Owner (void, return, discount, quick registration) | MUST-P1 | High / daily | M | I | Control without swapping logins |
| CAP-05 | Two-factor sign-in for Owner and Admin Operasional | DECISION D-10 | Medium | S | M | Built into the starter kit |
| CAP-06 | Multi-outlet UI (switcher, outlet admin, per-outlet filters) | DECISION D-02 | Unknown | M | H | Schema and authorization are outlet-scoped in P1 regardless |
| CAP-07 | Products: name, code (auto), selling price, unit, category, minimum stock, track stock, sellable or store supply (not sold), active | MUST-P1 | High | M | H | |
| CAP-08 | Multiple barcodes per product, leading zeros kept, pack barcodes | MUST-P1 | High | S | H, M | |
| CAP-09 | Packs (e.g. Dus = 24 pcs) for receiving and scanning | MUST-P2 | Medium | S | M | Unit conversion rule BR-02 |
| CAP-10 | Categories | MUST-P1 | Medium | S | H | |
| CAP-11 | Register an unknown barcode, attach it to an existing product, or fill a missing price where it is scanned | MUST-P2 | High at go-live | M | I | Kasir screen: Admin Operasional and Owner directly, Kasir via approval; receiving and counts: the selling price optional |
| CAP-12 | CSV or Excel (.xlsx) import of products and opening stock with preview | DECISION D-07 | High once | M | I | Built as P2 by default |
| CAP-13 | Product photos | MUST-P1 | High | M | H, M | Promoted by the final owner directive: one photo per product with upload, replace, delete and preview; POS catalog grid and list thumbnails (COMMON-STANDARD §3.7) |
| CAP-14 | Variants (size, colour) | OUT | — | — | H | Each variant is its own product with its own barcode |
| CAP-15 | Per-outlet, wholesale or member prices | NEXT | Unknown | M | I | |
| CAP-16 | Barcode labels for products without a manufacturer barcode (58/80 mm or A4) | MUST-P2 | Medium / go-live week | S | M, I | COMMON-STANDARD IS-21; [04 PR-07](04-UI-UX.md#98-printing) |
| CAP-17 | Unified scan/search field with scanner rules | MUST-P1 | High / constant | M | M | Spec in COMMON-STANDARD §8 and [04 §9.1](04-UI-UX.md#91-scanner-input-kasir-specifics) |
| CAP-18 | Cart editing with undo, cart persistence, pending-checkout recovery | MUST-P1 | High | M | I | |
| CAP-19 | Cash payment with smart quick-cash buttons and large change display | MUST-P1 | High | S | M, I | |
| CAP-20 | Non-cash recording: QRIS, transfer, debit, credit card (+ optional reference) | MUST-P1 | High | S | M, H | Recording only, no integration |
| CAP-21 | Split payment across methods | MUST-P2 | Medium | S | H | |
| CAP-22 | Transaction discount (Rp or %) | DECISION D-04 | Medium | S | H | Mechanism built as P2 |
| CAP-23 | Tax lines (PPN/PB1) | DECISION D-03 | Unknown | M | H | Not built by default |
| CAP-24 | Receipt 58/80 mm via browser print; reprint marked SALINAN | MUST-P1 | High | M | M, H | No silent-print promise |
| CAP-25 | Receipt code (Code128) — scan a receipt to open the sale | MUST-P2 | Medium | S | I | |
| CAP-26 | Keyboard shortcuts and quantity multiplier (`12*` then scan) | MUST-P2 | Medium | S | I | |
| CAP-27 | Scan sounds (per-device toggle) | MUST-P2 | Medium | S | I | |
| CAP-28 | Park/hold carts | NEXT | Unknown | M | I | Ask if queues or table service exist |
| CAP-29 | Customers, loyalty, credit sales (kasbon) | NEXT | Unknown | L | H | Not evidenced as required |
| CAP-30 | Payment gateway, dynamic QRIS, EDC integration | OUT | — | — | M | |
| CAP-31 | Offline selling | OUT | — | — | M | Short outages handled by retry (CAP-18) |
| CAP-32 | Silent printing, cash-drawer kick | OUT | — | — | M | Optional Chrome kiosk printing documented in 06 HW-05 |
| CAP-33 | E-receipt via WhatsApp link | NEXT | Medium | M | I | |
| CAP-34 | Open shift with remembered float; cash in/out with reasons | MUST-P1 | High / daily | S | M, H | |
| CAP-35 | Blind cash count, recount kept, difference note, shift recap print | MUST-P1 | High / daily | M | M, I | |
| CAP-36 | Denomination calculator when counting | MUST-P2 | Medium | S | I | |
| CAP-37 | Void a whole sale while its shift is open (approval) | MUST-P1 | Medium | M | M, H | |
| CAP-38 | Partial/full return with approval, restock choice and refund method | MUST-P1 | Medium | M | M, H | |
| CAP-39 | Per-outlet stock balances, immutable ledger, integrity check | MUST-P1 | High | M | M, H | |
| CAP-40 | Receiving: scan, quantity, cost, supplier suggestions, delivery-note number | MUST-P1 | High | M | M, H | |
| CAP-41 | Issue: usage, damaged, expired, lost, sample, other | MUST-P1 | Medium | S | M, H | |
| CAP-42 | Stock count (opname and quick correction) that stays correct while selling; approval to post | MUST-P1 | Medium / weekly | M | M, H | Manual "adjustment" merged into count; one-line correction from a Kasir line is P2 |
| CAP-43 | Negative-stock policy per outlet | MUST-P1 + DECISION D-06 | High | S | H | |
| CAP-44 | Low-stock and negative-stock attention items | MUST-P1 | Medium | S | H | |
| CAP-45 | Transfers between outlets | NEXT | Depends on D-02 | M | H | |
| CAP-46 | Purchase orders, supplier master, payables | NEXT | Unknown | L | H | Receiving covers stock and cost |
| CAP-47 | Recipes/BOM deducting ingredients on sale | OUT | — | — | M | ATK retail sells finished goods (owner, 2026-12-04) |
| CAP-48 | Camera barcode scanning on phones | NEXT | Medium | M | I | Prioritise if the storeroom has no scanner |
| CAP-49 | Home "today": net sales, transactions, payment mix, open shifts, attention list | MUST-P1 | High / daily | S | I, H | Meaningful numbers, no vanity charts; setup checklist is P2 |
| CAP-50 | Reports: sales by day, products and best sellers, payments, cashiers and shifts, cash in and out by reason, returns and voids, stock and low stock | MUST-P1 | High | M | H | Definitions BR-30 |
| CAP-51 | Cost (HPP) and gross profit, moving average | MUST-P1 | High | M | H, M | Cost data captured regardless (BR-15) |
| CAP-52 | Report print and CSV export | MUST-P2 | Medium | S | I | Owner likely uses Excel [A] |
| CAP-53 | Expenses module | NEXT | Medium | M | H | Shift cash-out reasons cover drawer expenses |
| CAP-54 | Scheduled reports and notifications | OUT | — | — | H | Home attention list instead |
| CAP-55 | Outlet and receipt settings, payment methods, units | MUST-P1 | Low | S | H | |
| CAP-56 | Audit log (writes and viewer) | MUST-P1 | Medium | S | H, M | |
| CAP-57 | Device test: scanner diagnostics and test receipt | MUST-P1 | Medium | S | M | |
| CAP-58 | Installable web-app icon (PWA manifest, no offline) | MUST-P2 | Medium | S | I | Icon needs D-10 |
| CAP-59 | Dark mode and appearance switch | OUT | — | — | M | Light theme only (COMMON-STANDARD §6); the starter kit's switch is removed |
| CAP-60 | Public REST API, background worker, Valkey | OUT (release) | — | — | H | Optional later, see 02; the only scheduled work is the file backup and pruning (COMMON-STANDARD §3.6) |
| CAP-61 | Legacy data migration | DECISION D-07 | — | — | M | Default clean start |
| CAP-62 | Scale (variable-weight) barcodes with embedded weight or price | OUT | — | — | I | ATK retail sells no weighed goods; goods sold by length (plastik sampul per meter) use a decimal quantity |
| CAP-63 | Catalog grid on the Kasir screen: product cards with photo, price and stock state, category chips; favourites stay NEXT | MUST-P1 | High | S | M | The final owner directive asks for a POS with product photos; scanning stays the fastest path (04 §7, W-01, W-02) |
| CAP-64 | Phone bottom navigation bar | MUST-P1 | High on phones / daily | S | M | COMMON-STANDARD §5.3; destinations per role in [04 §5.1](04-UI-UX.md#51-menu-and-start-page-by-role) |

### 4.1 Historical requirement disposition

| BantuKasir requirement [H] | Disposition | Where |
|---|---|---|
| Login/logout, roles, multi-store readiness, store-scoped access | Retained with three roles (owner, 2026-12-05) | CAP-01, CAP-02; multi-outlet UI per D-02 |
| Password reset (email), session/device tracking | Merged: Owner reset with temporary password; logins audited | CAP-03, CAP-56 |
| Products (incl. buy/sell price, unit, min stock, active), categories, units | Retained (one photo per product) | CAP-07–10, CAP-13 |
| Product variants | Merged: a variant is a product | CAP-14 |
| Customers | Deferred | CAP-29 |
| Suppliers, purchases | Merged into receiving (supplier name with suggestions, cost); masters deferred | CAP-40, CAP-46 |
| Expenses | Merged into shift cash-out reasons; module deferred | CAP-34, CAP-53 |
| Cash registers and sessions | Retained as per-cashier shifts | CAP-34, CAP-35 |
| Discounts, taxes | Discount mechanism built, policy D-04; tax D-03 | CAP-22, CAP-23 |
| Cash, non-cash, mixed payment, change, receipt, invoice | Retained; A4 invoice deferred | CAP-19–21, CAP-24 |
| Authorised void and refund | Retained with on-the-spot approval | CAP-04, CAP-37, CAP-38 |
| Stock in/out, adjustment, opname, transfer, minimum alert, history | Retained; adjustment merged into count; transfer deferred | CAP-39–45 |
| Reports (period, store, cashier, best sellers, gross profit, expenses, low stock, payment recap) | Retained; gross profit per D-01; expenses via cash-out reasons | CAP-49–52 |
| Audit events (login, logout, product/price/stock changes, voids, role and store changes) | Retained | CAP-56, BR-26 |
| REST `/api/v1`, worker, cache/queue service, CORS | Out for the release: same-origin app with database-backed facilities; one scheduled task runs the file backup and pruning | CAP-60 |

## 5. Minimum safe release

If the deadline is at risk, the release may ship with every MUST-P1 capability and **no** MUST-P2 capability; each cut is reported, never hidden. P1 is never traded for P2. Correctness rules (BR), authorization, idempotency, the stock ledger, shift reconciliation, backups and the release gate are not cuttable.

## 6. Business rules

Rules are numbered BR-xx and referenced by tests ([06](06-TEST-SECURITY.md)). `round()` means round half up to a whole rupiah (half away from zero for negative values). `mulDiv(a, b, c)` = `round(a × b ÷ c)` computed with exact integers.

### 6.1 Money, quantity and units
- **BR-01 Money.** Whole rupiah stored as integers; no floating point anywhere. Display `Rp 12.500` (id-ID).
- **BR-02 Quantity and units.** Every product has one base unit (pcs, rim, pak, kotak, lusin, m, …). Quantities are stored in thousandths of the base unit; units that do not allow decimals accept whole numbers only. A **pack** (e.g. *Dus* = 24 pcs) converts to base quantity on entry; scanning a pack barcode adds one pack. Quantity input accepts one decimal separator (comma or dot), up to 3 decimals, no thousand separators: `1,25` and `1.25` both mean 1.25.

### 6.2 Sale totals
- **BR-03 Line amount** = `round(qty × unit price)`. Examples: 3 pcs × 4.500 = 13.500; 2,5 m × 6.000 = 15.000; 1,333 m × 9.999 = 13.328,667 → **13.329**.
- **BR-04 Transaction discount** (only if D-04 allows): an amount, or a percentage with up to two decimals: `discount = round(subtotal × percent ÷ 100)`; never above the subtotal. The discount is allocated to lines in proportion to line amounts: each line gets the floor of its exact share; the leftover rupiah go one by one to the lines with the largest fractional parts (ties: earlier line). Example A: lines 60.000 and 40.000, 10% → 6.000 and 4.000. Example B: three lines of 10.000, discount Rp 1.000 → shares 333,33 each → **334, 333, 333**. Example C: subtotal 99.999 × 12,5% = 12.499,875 → **12.500**. Implementation notes (VS13): a percentage is sent and stored as basis points (12,5 % = 1250, exact integer); a discount equal to the subtotal is refused because the grand total must stay above Rp 0 for BR-07 payments to exist ("Diskon tidak boleh menghabiskan seluruh total."); a discount that rounds to Rp 0 is refused.
- **BR-05 Tax.** None unless D-03 defines it; prices are final.
- **BR-06 Grand total** = subtotal − discount (+ tax only if D-03).

### 6.3 Payments
- **BR-07** Sum of applied payment amounts = grand total, exactly. Non-cash amounts may not exceed the amount still due. At most one cash line; `cash applied = grand total − non-cash total`; cash tendered ≥ cash applied; `change = tendered − cash applied`. Examples: total 125.000, cash 150.000 → change 25.000. Split: QRIS 100.000 + cash tendered 50.000 → cash applied 25.000, change 25.000.
- **BR-08** A sale requires an OPEN shift of the cashier at the current outlet; every money movement belongs to exactly one shift.

### 6.4 Shift and cash
- **BR-09** One shift per user per outlet is OPEN or COUNTED at a time. Opening float ≥ 0 (suggested: the user's previous float). `expected cash = float + cash applied in sales of the shift − cash refunded through the shift + cash in − cash out`. Closing is blind for whoever counts, also an Admin Operasional or the Owner counting another user's shift: the counted amount is submitted before expected cash is shown, and until then nobody is sent the expected cash, the difference or the figures it is made of (cash sales, refunds, cash in and out, sales total, non-cash split, the amount of each sale in the shift), on the shift pages, on Beranda, in reports or in exports; a counted shift that goes back to selling is blind again; the first count is kept if the cashier recounts: every count stays in the append-only history and is audited, and a first count that did not match stays visible to the Owner on Beranda, in the shift list, the Kasir & shift report and its CSV even when the recount matches (KASIR-GAP-009). `difference = counted − expected`; a note is mandatory when the difference ≠ 0. A CLOSED shift is immutable. Example: float 200.000 + cash sales 1.150.000 − cash refunds 25.000 − cash out 80.000 = expected 1.245.000; counted 1.240.000 → difference **−5.000 (kurang)**.
- While a shift is COUNTED, selling and cash movements are blocked; "Kembali berjualan" returns it to OPEN.

### 6.5 Void and return
- **BR-10 Void** cancels a whole sale; allowed only while the sale's shift is OPEN and the sale has no returns. It requires `sales.void` or an approval. All payments are reversed into the original shift (cash lowers expected cash), tracked stock returns at the original line cost, status becomes VOIDED, and the sale is excluded from sales metrics (BR-30).
- **BR-11 Return** (partial or full) of completed sales: per line, quantity ≤ sold − already returned; reason required; "return to stock" per line (default yes; default no for reason *Rusak*); refund method chosen (default: cash if the sale had cash, otherwise its first non-cash method); executed in the initiator's OPEN shift (cash refunds leave that drawer); requires `sales.return` or an approval. Time limit only if D-05 sets one.
- **BR-12 Return amounts.** For `r` of `Q` units of a line with net amount `N` and cost `C`: amount = `mulDiv(N, r, Q)`, cost portion = `mulDiv(C, r, Q)`; the return that reaches `Q` takes the exact remainder. Example: line 3 pcs, net 54.000, cost 6.600 → return 1 = 18.000 (cost 2.200); return the last 2 = 36.000 (cost 4.400). Non-divisible: net 10.000 for 3 → 3.333, 3.333, then **3.334**.

### 6.6 Stock
- **BR-13** Stock is kept per outlet and product when "track stock" is on. Every change writes an immutable ledger movement; the balance equals the sum of its movements (checked by the integrity command).
- **BR-14 Negative stock** follows the outlet setting (D-06). When blocked, a sale, issue or count that would make the balance negative is rejected with the available quantity shown.
- **BR-15 Cost (moving average by total value).** Each balance holds quantity and total value (rupiah). Receiving adds its exact cost; issuing, selling or a count decrease removes `mulDiv(value, qty, balance qty)`, and removing the whole balance removes the whole value; a removal larger than a positive balance takes the whole value for the available part and the last purchase cost for the rest. When the balance is ≤ 0, the product's last purchase cost (last receiving value ÷ quantity) is used; with no cost history the cost is 0 and the line is flagged "HPP belum lengkap". A cost is never negative: when a positive balance carries a negative value (stock sold below zero at the last cost and then received at a lower cost), every removal from it also takes the last purchase cost (0 with no history) and is flagged "HPP belum lengkap"; `kasir:integrity` reports any such balance (COST-01). Such a balance no longer arises (KASIR-DEF-005 option A, owner decision 2026-12-13): an increase (receiving, a count, a return or a void) that lifts a balance from zero or below to zero or above leaves it valued at the cost of what came in, `mulDiv(value in, qty after, qty in)` (0 at qty 0), and the value left behind by stock sold below zero is booked as a REVALUE ledger row (quantity 0, the same source and document number), so nothing disappears and no receipt value or sale cost changes. Sale lines snapshot their cost; returns put back the snapshot portion (BR-12) only when restocked. Profit is shown only if D-01 enables costing. Examples: 10 pcs value 20.000 + receive 5 @ 2.600 (13.000) → 15 pcs, 33.000; sell 4 → cost `mulDiv(33.000, 4, 15)` = **8.800** → 11 pcs, 24.200; restocked return of 1 → +2.200 → 12 pcs, 26.400; sell all 12 → cost 26.400. Non-divisible: 3 pcs value 10.000 → sell 1 = 3.333, sell 2 = **6.667**. Negative (only if allowed): 0 pcs, last cost 2.600 → sell 2 → −2 pcs, −5.200; receive 10 @ 2.500 → 8 pcs, 19.800, revalued to 8 × 2.500 = 20.000 by a REVALUE of +200. Pack receiving: 2 Dus × 48.000 (Dus = 24) → +48 pcs, +96.000.
- **BR-16 Count (opname/correction).** Each counted line stores the counted quantity and the system quantity *at the moment it was counted*. Posting applies `delta = counted − system-at-count` to the current balance, so sales during counting stay correct. Example: system 10, counted 9, then 2 sold (balance 8) → posting −1 → 7 (= 9 − 2). Uncounted products are never changed. Saving a line again with the same quantity keeps its snapshot; a new quantity takes a new one. A line whose product another document (a count or a one-line correction) posted a count for after the line's snapshot is refused at posting and marked on the sheet, so the same difference is never applied twice; saving it again, even with the same quantity, takes a new snapshot (KASIR-DEF-006). Value effect: decreases use BR-15; increases use the current average (value ÷ qty when both > 0), else last purchase cost. The count is blind on the server: the sheet and its replies carry no system quantity, difference or current balance until a holder of `stock.count_post` opens the review (**Tinjau selisih**, audited); a count is posted only after its review, a quantity changed after it is allowed and audited with the old and new quantity, and a cancelled count never shows system quantities. Posting requires `stock.count_post` or an approval (D-06).
- **BR-17 Receiving**: quantity > 0; cost per entered unit ≥ 0 (required when costing is enabled, else optional); supplier name optional with suggestions from earlier receipts; delivery-note number optional. A line without cost is valued at the current average (value ÷ qty when both > 0), else the last purchase cost, else 0 with the flag "HPP belum lengkap"; it does not change the last purchase cost.
- **BR-18 Issue**: quantity > 0; reason required (Dipakai/produksi, Rusak, Kedaluwarsa, Hilang, Sampel/promosi, Retur ke pemasok, Lainnya); cost removed per BR-15.
  - *Retur ke pemasok* names a posted receipt (TB) of the outlet: only its products, at most what it received less earlier returns of it. The value removed is the receipt's own cost for the quantity, never more than a positive balance holds, and the whole balance value when the return empties it (KASIR-GAP-002).
  - *Batal penerimaan*: a posted receipt is cancelled whole by a BK with reason `batal_penerimaan` that removes every line at its own quantity and value, so quantity, value and last purchase cost are what they were before the receipt (plus anything received since). Allowed only while none of its stock has left since the receipt (no later sale, issue, supplier return or count decrease of its products); otherwise `RECEIPT_USED` and the goods go back with *Retur ke pemasok*. Only an Owner cancels; an Admin Operasional asks for the Owner's PIN (BR-25, R2). The receipt shows *Dibatalkan* with the cancelling BK, and both stay in Riwayat dokumen and on the stock cards (KASIR-GAP-002).

### 6.7 Products and codes
- **BR-19 Codes.** Product code (SKU) is unique, case-insensitive, generated when left empty (`P000123`). Barcodes are unique across all products and packs, stored exactly as scanned after trimming (leading zeros kept, case-sensitive), 1–64 printable characters, and may not equal another product's code. Lookup order: exact barcode, then exact product code. No fuzzy match for scans.
- **BR-20** A product can be sold only if active, sellable and priced (> 0). Price changes affect future sales only; sale lines keep name, code, unit, price and cost snapshots.
- **BR-21** Products and users are deactivated, never deleted, once referenced. A product that still holds stock (a balance with a quantity or value other than 0 in any outlet) can be neither deactivated nor switched to untracked stock until a count brings it to 0, so every balance stays in the ledger and the stock value.
- **BR-32 Quick registration (QREG).** Who registers an unknown barcode from Kasir, Terima or Hitung:
  - Admin Operasional and the Owner register it directly; Kasir needs a `products.quick_register` approval.
  - On the Kasir screen two fields are required: the selling price and **Jumlah di toko sekarang** (≥ 1, counting the units on the shelf and those the customer brings).
    - One commit saves the product, its barcode and an opening count. The count is an `SO` document, POSTED, with one line: system 0, counted = that quantity.
    - The sale that follows therefore keeps the ledger complete (BR-13) and never makes the balance negative (BR-14).
  - From Terima and Hitung the price is optional and the quantity comes from the document line.
- **BR-31 Product photo.** A product has at most one photo, optional, set, replaced or removed through the product form by users with `products.manage`. Limits, processing, storage and display follow COMMON-STANDARD §3.7. Sales and documents never depend on a photo, and photos never print.

### 6.8 Numbering and business day
- **BR-22** Document numbers are sequential per outlet, document type and business day, never reused: sale `KODE-YYMMDD-NNNN` (e.g. `LTS1-261205-0007`), return `RT-KODE-YYMMDD-NNNN`, receiving `TB-…`, issue `BK-…`, count `SO-…` (e.g. `SO-LTS1-261205-0001`). `KODE` is the outlet code (2–6 uppercase letters or digits), set at install and fixed after the first document.
- **BR-23** Business day and all displayed times use Asia/Jakarta (WIB); instants are stored in UTC, business dates as WIB dates; formats follow COMMON-STANDARD §5.5 (`08 September 2026`, `08-09-2026`, `14:35`).

### 6.9 Users, roles and approvals
- **BR-24** One role per user. Owner sees every outlet; other users see only assigned outlets. Only Owners manage users and roles (R2): Admin Operasional and Kasir never create, edit, reset or deactivate accounts. Nobody can deactivate themselves; at least one active Owner always exists. Deactivation, password reset and role change end the user's sessions.
- **BR-25 Approval.** The approver must be active, assigned to the outlet, hold the target permission and `approvals.give`, have a PIN, and not be the requester. PIN = 6 digits, stored hashed. 5 wrong PINs lock that approver's PIN for 15 minutes. An approval is a 5-minute token bound to action, record, requester and outlet. Every approval and failure is audited.
- **R-VIEW** Kasir browse only their own sales, but may open any sale of the outlet by its exact receipt number (typed or scanned) to reprint or return it.

### 6.10 Audit and receipts
- **BR-26 Audited events:** login (success/fail), logout, user create/update/role/outlets/deactivate/password reset, PIN change, product create/update/price change/deactivate, barcode add/remove, photo set/remove, category changes, sale void, return, discount (with approver), shift open/count/recount/resume/close with difference, cash in/out, receiving, issue, count post/cancel, CSV import, outlet/payment-method/unit settings, numbering raised after a restore, approval granted/failed. Entries are append-only and never contain passwords, PINs or tokens.
- **BR-27 Receipt** shows outlet name/address/phone, header text, number, WIB date-time, cashier, lines (name, qty × price, amount), subtotal, discount, total, payments, change, footer; reprints say **SALINAN**; return receipts show the original number. A sale has one original: only the selling cashier's first receipt of a completed sale; the server renders every later receipt, every other viewer's and any of a voided sale as **SALINAN**, and a voided sale's receipt also says **DIBATALKAN** and that it is not proof of payment (KASIR-DEF-003).
- **BR-28 Idempotency:** every commit (checkout, return, void, receiving, issue, count post, cash movement) and every create (shift open, count start, product, category, unit, payment method, user, approval grant) carries a client UUID, created at the first activation (COMMON-STANDARD CS-04); repeating it returns the original result and never duplicates.

### 6.11 Report definitions (BR-30)
Period = WIB dates. Voided sales are excluded from every sales metric and listed under returns and voids.
- **Penjualan kotor** = Σ line amounts of non-voided sales dated in the period. **Diskon** = Σ allocated discounts of those sales. **Retur** = Σ return amounts (type RETURN) dated in the period. **Penjualan bersih** = kotor − diskon − retur.
- **Transaksi** = count of non-voided sales; **rata-rata per transaksi** = Σ grand totals ÷ transactions.
- **Per metode** = Σ payments of non-voided sales − Σ refunds of returns, by method and date, of the shifts whose cash is counted: a sale belongs to the shift that sold it, a refund to the shift that paid it. Shifts still OPEN are left out, because their cash would give the expected cash away (BR-09), and the screen and the CSV say "Belum termasuk {n} shift yang belum dihitung". So Σ per metode = penjualan bersih − the net sales of those shifts, and exactly penjualan bersih once every shift is counted. Per kategori covers every sale.
- **HPP** = Σ cost of non-voided sale lines − Σ cost portions of restocked return lines; **laba kotor** = penjualan bersih − HPP (shown only if D-01 enables costing; lines with missing cost are flagged).
- **Shift** figures use BR-09, and the sales total of the list leaves out the shifts still OPEN; **kas masuk/keluar** = cash movements of the counted shifts whose business date is in the period, with the same note about shifts left out, Σ per reason and direction (equal to Σ cash in and cash out of those shifts); **stok menipis** = tracked, active, minimum > 0 and balance ≤ minimum; **nilai stok** = Σ balance values of active tracked products (costing only); balances of inactive or untracked products are listed apart as "Di luar nilai stok", and the two add up to every balance of the outlet.

## 7. Owner decisions

Build defaults let work continue and are switchable by configuration or contract data, not rewrites. On 2026-12-13 the owner delegated the remaining routine decisions within the approved scope; every open item is now decided in the register of §7.1, which wins over a *Default* cell below.

| ID | Question | Options | Build default (pending) | Impact / needed by |
|---|---|---|---|---|
| D-01 | Costing: show HPP and gross profit? (The business type is settled: ATK retail without recipes, owner 2026-12-04.) | (a) Costing on (moving average, BR-15) · (b) Costing off | **Decided by the owner 2026-12-05: (a)** costing on (`KASIR_COSTING=on`): receiving cost required (BR-17), cost snapshots on sale lines, and HPP, gross profit, margin and stock value for the Owner (`reports.costing`), with missing cost flagged and never estimated; cash-shift differences stay out of profit; store supplies tracked as non-sellable items issued manually | Settled |
| D-02 | How many outlets (and counters) at go-live? | 1 · several | 1 outlet; multi-outlet-ready data | Several adds outlet admin + switcher (~2 h); transfers stay NEXT. Day 1 |
| D-03 | Do prices need PPN lines on receipts and reports? | None · inclusive · exclusive, rate | None, prices final | Tax adds ~0.5–1 day → after go-live unless critical. Day 1 |
| D-04 | May staff give discounts? Who, and any limit? | No discounts · transaction discount by Owner and Admin Operasional, Kasir with approval · with a maximum % | Transaction discount; Kasir needs approval; no maximum (`KASIR_DISCOUNT=on`) | Off = hide feature. Day 2 |
| D-05 | Void/return policy: who approves, refund time limit, blind cash count acceptable? | — | Approver = Admin Operasional or Owner via PIN; void only while the shift is open; returns without time limit; blind count on | Day 2 |
| D-06 | Negative stock and count posting | Block · allow with warning; who posts counts | Block (historical rule), toggle per outlet; counts posted by Admin Operasional or Owner | If opening stock will be incomplete at go-live, allowing negative stock temporarily avoids blocked sales. Day 3 before go-live |
| D-07 | Legacy data and initial catalog: any running BantuKasir data to migrate? Existing product list (Excel) to import with opening stock? | Clean start · import CSV or XLSX | Clean start; CSV/XLSX import built as P2 | Provide the sanitized file privately (never in the repo). Day 2 |
| D-08 | Operations access and release control | Server setup by the Hostinger Agent with the prompt in [07 §12](07-DEPLOYMENT.md#12-hostinger-agent-prompt-copy-ready), each step approved · or by the owner by hand. Each release authorized by the owner merging the release PR · or telling the execution agent to merge it. Coolify **Concurrent builds = 1**, which also affects Latansa Jogja | Hostinger Agent setup with approval per step; release only on owner authorization; Concurrent builds = 1 requested | Before VS11 (Sat 5 Dec) |
| D-09 | Off-server backup destination, one decision for both apps (COMMON-STANDARD §12.5) | One S3-compatible free-tier provider with a private bucket and key per app and provider encryption · none | None → reported as a gap; daily local backups + owner's weekly download | Before go-live |
| D-10 | Brand and sign-in security: may the logos be published in the public repo (colour + white, stacked + horizontal; trimmed, mark-only icon derived)? Require 2FA for Owner and Admin Operasional? | — | **Logos decided by the owner 2026-12-05:** the original logo is a private production asset, provisioned on the files volume (`brand.logo`), never in the repository, its history, CI artifacts or images; the text wordmark is the fallback until it is provisioned. 2FA: available but optional (pending) | 2FA before go-live |
| D-11 | Product import: a file imported twice, or rows that can only be told apart by their name | Allow · reject ambiguous duplicates | **Decided by the owner 2026-12-10 (VS15 D1): reject.** A file whose normalized content already imported successfully is refused as a whole (preview and commit, also two previews of one file); a row with neither a code nor a barcode is refused when its normalized name is already a product's (active or not) or is in another row, with the row numbers and what to do. Products of the same name told apart by a code or barcode stay allowed (BR-19 keeps no name uniqueness) | Settled |

### 7.1 Decision register (owner decisions 2026-12-13)

Decided by the owner or under the owner's delegation of 2026-12-13. "Real-world setup" names what only the owner can supply; the build stays safe without it.

| ID | Decision | Rationale | Implementation | Regression | Real-world setup or professional validation |
|---|---|---|---|---|---|
| D-02 | One outlet at go-live; data and screens stay multi-outlet ready | The documented default; a second outlet needs no rewrite | Outlet scope R1; switcher cut (CAP-06, contracts/cuts.json) | FT-ACL-02 | Outlet name and code at installation |
| D-03 | No tax lines: prices are final and receipts and reports show no PPN | The documented default; no PKP status may be assumed | No tax field or code path (BR-05) | FT-SALE-01 | If the business is or becomes PKP, a tax adviser confirms the treatment before tax lines are built |
| D-04 | Transaction discount by Owner and Admin Operasional; a Kasir needs an approval; no maximum (`KASIR_DISCOUNT=on`) | The documented default | BR-04, BR-25 | FT-SALE-01, E2E-POS-03 | — |
| D-05 | Approver is an Admin Operasional or the Owner by PIN; void only while the shift is open; returns without a time limit; blind count on | The documented default | BR-10, BR-11, BR-09, BR-25 | FT-SALE-03, FT-RET-01, FT-SHIFT-02 | — |
| D-06 | Negative stock is blocked in every outlet (default off switch); posting counts needs `stock.count_post` or an approval | The owner's decision; the Owner-only, audited switch per outlet stays off and is only a documented emergency measure | BR-14, outlet settings | FT-SALE-01, FT-ADMIN-01 | — |
| D-07 | Clean start; the catalog comes in through the CSV/XLSX import | The documented default | Product import, D-11 | FT-IMPORT-01, FT-IMPORT-DUP | The owner supplies a sanitized product file privately, never in the repository |
| D-08 | Server setup by the owner or Hostinger Agent with step-by-step approval; releases and migrations only on explicit owner authorization; Coolify Concurrent builds = 1 | The owner's decision (Phase 1 authorizations 2026-12-11 and 2026-12-13); protects production and the sibling app | `docs/07-DEPLOYMENT.md` §3, §5, §12; `release.yml`; `kasir:migrate` | FT-DB-02, `workflows.test.ts` | Owner authorizes each release PR merge and each migration; Concurrent builds = 1 applied 2026-12-11 |
| D-09 | No off-server backup destination until the owner provides one; the missing external copy stays a Backup & Pemulihan warning | No provider, account or key may be invented; Rp0 | docs/09 §6.4 warnings, HOME-ATTN-BACKUP | FT-RPT-02 | An S3-compatible free-tier bucket and key per app, entered by the owner on the server |
| D-10 | The Owner must use two-step verification; Admin Operasional and Kasir may | The owner's decision | `KASIR_OWNER_2FA=on`, `EnsureOwnerTwoFactor` | FT-AUTH-03, FT-AUTH-04 | The Owner keeps the recovery codes somewhere safe |
| A-7 | No customer accounts, credit sales or customer debt in Kasir | The owner's decision | Not built (CAP-28/29 OUT) | — | — |
| KASIR-GAP-007 | No cash rounding: cash is taken, counted and given back to the rupiah | The owner's decision | Checkout, BR-09 | FT-SALE-01 | — |
| KASIR-GAP-009 | A recount stays allowed to the person counting or a supervisor; every count is kept and audited, and a first count that did not match stays visible to the Owner | The owner's decision; financial history is never overwritten | `shift_counts` (append-only), first-count difference on Beranda, shift list, report and CSV | FT-SHIFT-02 | — |
| KASIR-DEF-005 (option A) | When stock sold below zero is received or counted back to zero or above, the balance is valued at the cost of what came in, and the value left behind is booked as an explicit REVALUE ledger row | The audit's recommendation; no value disappears and no history changes | `StockLedger::move`, BR-15 | FT-SALE-02, FT-INV-01, UT-MONEY-01 | An accountant confirms how REVALUE rows (a correction of the cost of goods sold earlier) are treated in the books before relying on them for tax |
| KASIR-GAP-008 | Closed by the rows above: every D-series default and A-7 is decided | — | — | — | — |

## 8. Assumptions to validate [A]

| ID | Assumption | If wrong |
|---|---|---|
| A-1 | One outlet, 1–3 cashiers, one counter at go-live | D-02 |
| A-2 | Chrome (current) on Windows/Android tablet or PC at the counter; Android phones for Admin Operasional and the Owner; thermal printer has an OS driver | HW checklist adapts; iOS Safari supported but less tested |
| A-3 | Internet is normally available at the counter; short outages are tolerable with retry | Offline selling is OUT |
| A-4 | ≤ 5,000 active products (catalog preloaded on POS and stock screens) | Switch to server search beyond that (planned fallback) |
| A-5 | Prices in whole rupiah, final (no tax lines) | D-03 |
| A-6 | Staff are first-time users who learn each role in ≤ 15 minutes | UX validation checklist in 06 |
| A-7 | No customer accounts, credit sales or table service needed at go-live | CAP-28/29 |
