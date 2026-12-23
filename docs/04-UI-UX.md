# 04 — UI/UX: journeys, screens, interaction and design system

Status: planning baseline v1.3 (2026-12-05). **Owner-approved 2026-12-05.** Users, scope and business rules: [01-PRODUCT.md](01-PRODUCT.md). Every visible action is contracted in [contracts/actions.json](../contracts/actions.json); access in [contracts/permissions.json](../contracts/permissions.json); diagrams in [05-FLOWS.md](05-FLOWS.md). UI copy is Indonesian; this document is English.

Shared rules live in [COMMON-STANDARD §5–§8](../COMMON-STANDARD.md#5-ux-and-mobile-first-standard): mobile-first order, breakpoints, navigation, component patterns, writing, accessibility, tokens, motion, scanning and commit safety. This document owns Kasir's journeys, screens, wireframes, Kasir-specific interaction rules and copy.

## 1. Method and evidence

- **Method:** task analysis of the personas in [01 §2](01-PRODUCT.md#2-users-and-pain-points), a cognitive walkthrough of a first-time user for each critical job, and established POS and inventory heuristics. **This is simulated UX, not user testing.**
- **"Now" journeys are inferred [A].** No current-process evidence was supplied; the baseline is the historical BantuKasir requirement structure (a menu per entity: registers, purchases, suppliers, adjustments) plus common small-shop practice (paper notes, calculator). Step counts are estimates.
- **Validation:** the targets in [section 13](#13-ux-acceptance-targets) are checked with real staff using the UX checklist in [06](06-TEST-SECURITY.md) before go-live and observed on the first trading day.
- **Step convention:** a step is one deliberate action (tap/click, key command, or filling one field). Item scans are not counted.
- **Guidance applied:** DesainPakeAI guides design-quality, layout-responsive, color-system, accessibility, product-writing, typography and ui-polish-motion (fetched 2026-12-04). The interactive preview, which the owner reviews, and the DesainPakeAI prototype, a reference only, are described in [section 14](#14-interactive-preview-desainpakeai-reference-and-briefs).

## 2. Critical journeys: now vs proposed

### J-01 First sign-in — all roles
- **Entry:** bookmark or installed app → Masuk. **Information:** username, temporary password (from the Owner), a new password.
- **Now [A] (~4):** shared or emailed password, email-based login, no forced change.
- **Proposed (5):** username + temporary password → **Masuk** → new password twice → **Simpan** → role start page (UXD-01).
- **Done when:** the user's own start page opens. **Recovery:** "Username atau kata sandi salah."; 5 attempts per minute then a wait message; forgotten password → the Owner issues a new temporary password (no email).

### J-02 Open a shift — Kasir
- **Entry:** sign-in lands on Kasir. **Information:** cash now in the drawer.
- **Now [A] (~5):** separate cash-register menu, open session, type float, return to selling.
- **Proposed (1):** "Buka shift" card with the previous float prefilled → **Buka shift**. A shift still open from an earlier day shows a non-blocking warning with **Tutup shift**.
- **Done when:** scan field active, header chip "Shift buka". **Recovery:** wrong float is visible on the shift recap and explained in the close note; Admin Operasional and the Owner see every shift.

### J-03 Sell three items for cash — Kasir
- **Entry:** Kasir screen. **Information:** items (scan or name), quantity changes, method, cash received.
- **Now [A] (~12):** open sales menu; type and pick each item; open payment page; type cash; save; print; return to menu.
- **Proposed (3):** scan × 3 → **Bayar** (F9) → quick-cash chip → **Selesaikan pembayaran** → receipt prints automatically; the next scan starts the next sale (UXD-06).
- **Done when:** "Transaksi selesai", the sale number and a large change amount; cart empty. **Recovery:** RC-01 unknown outcome, RC-08 price changed, stock-blocked line with its reason; cart survives reload and sign-out (RC-04).

### J-04 Correct the cart — Kasir
- **Proposed (1 per fix):** −/+ stepper or tap the line to type a quantity; type `3*` before scanning to add 3; × removes the line with **Urungkan** in the toast; **Kosongkan** clears the cart with **Urungkan**.
- **Done when:** line and total update immediately. **Recovery:** undo for 6 seconds; quantities above available stock are flagged on the line.

### J-05 Unknown or unpriced item — Kasir with Admin Operasional
- **Now [A] (~10 + walking):** stop the sale, ask the back office to add the product, come back.
- **Proposed (~4):** error tone + banner "Barcode … belum terdaftar" → **Daftarkan** (Admin Operasional and the Owner directly; Kasir after an approver's PIN) → name, price, unit, *Jumlah di toko sekarang* (opening count, BR-32) → **Simpan & tambahkan** → the item is in the cart. Alternative: **Tambahkan ke produk lain** attaches the barcode to an existing product; **Cari manual** finds it by name.
- **Done when:** item in the cart and the barcode works next time. **Recovery:** the unhandled code stays listed in a chip "1 barang belum terdaftar" until handled or dismissed, so an item is never skipped silently.

### J-06 Give a discount — Kasir (D-04)
- **Proposed (3 + PIN):** **+ Diskon** → Rp or % with live preview → **Terapkan** → an approver's PIN (Admin Operasional or Owner).
- **Done when:** discount line in the summary with the approver's name. **Recovery:** wrong-PIN count; removing the discount has undo; an approval that expired before payment is requested again at payment.

### J-07 Reprint, void or return — Kasir / Admin Operasional
- **Entry:** Transaksi → scan the receipt code or type the number (also accepted on the Kasir scan field).
- **Now [A] (~6):** browse history by date, find the sale, act.
- **Proposed:** scan receipt → detail → **Cetak ulang** (1) · **Retur**: quantities, reason, restock, refund method → **Simpan retur** → PIN (4–5) · **Batalkan transaksi**: reason → confirm → PIN (3).
- **Done when:** copy printed "SALINAN", status "Dibatalkan", or return receipt printed. **Recovery:** void is unavailable once its shift is closed and the screen says to use Retur instead.

### J-08 Close the shift — Kasir
- **Now [A] (~6):** count cash with the expected amount visible, write differences on paper.
- **Proposed (4):** **Shift ▾ → Tutup shift** → type total or count per denomination → **Lanjut** (blind) → result; note required if different → **Tutup shift** → **Cetak rekap**.
- **Done when:** shift CLOSED, recap printed. **Recovery:** **Hitung ulang** (first count kept), **Kembali berjualan**; Admin Operasional or the Owner can close a forgotten shift.

### J-09 Receive a delivery — Admin Operasional
- **Entry:** Stok → **Terima barang**. **Information:** items, quantities (pcs or pack), cost if known, supplier name and delivery note (optional).
- **Now [A] (~15):** purchase menu that needs a supplier master; type each item.
- **Proposed (2 + quantities):** scan each item (pack barcodes add a pack) → adjust quantity/cost on the line → **Simpan penerimaan**.
- **Done when:** TB document number shown, stock increased. **Recovery:** the draft is saved on the device; unknown barcode → register in place, the selling price optional (UXD-08).

### J-10 Issue stock — Admin Operasional
- **Proposed (3 + quantities):** Stok → **Keluarkan barang** → reason → scan → quantity → **Simpan pengeluaran**.
- **Done when:** BK document. **Recovery:** blocked quantity shows the available stock (BR-14); draft saved.

### J-11 Count stock — Admin Operasional
- **Now [A]:** print a list, count on paper, retype adjustments product by product; sales during counting corrupt the result.
- **Proposed (3 + typing):** Stok → **Hitung stok** → **Mulai hitung** → scan each product and type the counted quantity (saved to the server per line; system quantity hidden and not sent) → **Tinjau selisih** (opens the review, audited) → **Posting penyesuaian**; the Owner sees every posted adjustment in Riwayat dokumen and the audit log.
- **Done when:** SO document posted; stock = counted − sold since counting (BR-16). **Recovery:** continue the draft on any device; **Batalkan hitungan**; uncounted products never change.

### J-12 Daily check — Owner
- **Now [A] (~6):** ask staff, read photos of notes, run reports with many filters.
- **Proposed (0–1):** open the app → the executive Beranda (W-12) shows today's net sales, transactions, payment mix, open shifts and an attention list; every number opens its detail.
- **Done when:** the owner knows sales, cash differences, voids and low stock. **Recovery:** Laporan → period → **Unduh CSV** for Excel.

### J-13 Add products and the initial catalog — Admin Operasional
- **Proposed:** Produk → **Tambah produk** → name, price, scan barcode → **Simpan & tambah lagi** (4 per product). Initial catalog: Produk → **Impor** → download template → fill in Excel → upload → preview with row errors → **Impor n produk** (D-07).
- **Done when:** products are sellable. **Recovery:** import saves nothing until the preview has no errors.

### J-14 Create a user or reset a password — Owner
- **Proposed (4):** Pengaturan → Pengguna → **Tambah pengguna** → name, username, role, outlet → **Simpan** → temporary password shown once to hand over.
- **Recovery:** **Reset kata sandi** issues a new temporary password and ends the user's sessions.

### J-15 Approve on the spot — Admin Operasional or Owner
- **Now [A] (~8):** the cashier signs out, the approver signs in, acts, signs out, the cashier signs in again.
- **Proposed (2):** on the requester's screen pick your own name → type the 6-digit PIN (submits on the sixth digit).
- **Recovery:** "PIN salah. Sisa n percobaan."; locked for 15 minutes after 5 failures; another approver can be chosen.

### J-16 Prepare a counter device — Admin Operasional / Kasir
- **Proposed (4):** Akun → **Perangkat ini** → scan in the test box (shows code, length, speed, suffix) → choose paper width → **Cetak struk uji**.
- **Done when:** "Scanner siap dipakai" and the test receipt prints. **Recovery:** hardware checklist HW-01…HW-06 in [06](06-TEST-SECURITY.md).

### J-17 Start the day's operations — Admin Operasional
- **Now [A] (~5):** walk the shelves, ask the cashiers and read paper notes to find what needs doing.
- **Proposed (0–1):** open the app → the operational Beranda (W-12A) lists the day's work queues with counts (counts to post, negative and low stock, products without a price or photo, cash differences, voids) and the next actions **Terima barang**, **Keluarkan barang**, **Hitung stok** and **Tambah produk**.
- **Done when:** every queue is handled or explained. **Recovery:** each count opens its filtered list; with nothing left the panel says so.

## 3. Novice walkthroughs (simulated)

Names are fictional.

**Rina — first day as Kasir (counter PC, USB scanner, 58 mm printer)**

| # | Moment | Risk | Design response |
|---|---|---|---|
| 1 | Receives username and temporary password on a slip | Mistyped characters | Usernames are lowercase and case-insensitive; temporary passwords avoid look-alike characters (0/O, 1/l/I) |
| 2 | Asked to create a password | Confusion, gives up | One-line reason, rules shown before typing, show/hide toggle |
| 3 | Sees "Buka shift" with Rp 200.000 | Wrong float | Label "Uang di laci sekarang"; last float prefilled but editable |
| 4 | Scans the first item | "Did it work?" | Beep, line highlight, live total, item count |
| 5 | Customer wants 3 of one item | Scans three times or types the wrong field | Stepper on every line; empty-cart hint "Ketik 3* lalu scan untuk 3 barang" |
| 6 | Item without barcode | Stuck | Type part of the name → result list → tap |
| 7 | Barcode not registered | Panic or silently skips it | Persistent chip, **Daftarkan** with an approver's PIN, or **Cari manual** |
| 8 | Customer pays Rp 50.000 for Rp 26.500 | Change mistakes | Quick-cash chip 50.000 → "Kembalian Rp 23.500" in large type |
| 9 | Presses Selesaikan twice | Duplicate sale | Button disabled in flight; same request ID (CS-03, CS-04) |
| 10 | Wi-Fi drops while paying | Double charge or lost sale | Automatic status check with a clear answer (RC-01) |
| 11 | Printer out of paper | No receipt | **Cetak ulang** on the result panel and on the sale |
| 12 | A customer returns an item | Wrong refund | Retur computes amounts (BR-12) and needs an approver's PIN |
| 13 | End of shift | Counts toward the expected figure | Blind count; first count kept; recount visible on the recap |
| 14 | Short by Rp 5.000 | Fear of blame | Neutral wording "Selisih kurang Rp 5.000. Tulis catatan singkat." |

**Budi — Admin Operasional in the storeroom (Android phone, Bluetooth scanner)**

| # | Moment | Risk | Design response |
|---|---|---|---|
| 1 | Delivery of 20 lines, some in boxes | Box vs piece confusion | Pack barcode adds 1 Dus; unit selector shows "= 24 pcs" |
| 2 | New product | Cannot receive it | Register in place, the price optional; a product without a price appears on the operational Beranda |
| 3 | Interrupted by a phone call | Loses typed lines | Draft saved on the device, "Draf dipulihkan" on return |
| 4 | On-screen keyboard covers the list | Slow, error-prone | "Scanner terpasang" hides the on-screen keyboard on scan fields; numeric keypad for quantities |
| 5 | Counts a shelf while the shop sells | Wrong adjustment | Per-line snapshot (BR-16), system quantity hidden while counting |
| 6 | Does not know whether the count is posted | Double work | Status chips "Draf", "Menunggu posting", "Diposting" |

**Owner (phone, evening)**

| # | Moment | Risk | Design response |
|---|---|---|---|
| 1 | Opens the app | Hunts through menus | Beranda shows today's figures first |
| 2 | Sees a cash difference | Cannot tell who or why | Tap → shift detail: counts, recount, note, cashier |
| 3 | Sees voids | Fraud concern | List with reason, approver and time |
| 4 | Needs a monthly file | Manual copying | Laporan → Bulan ini → **Unduh CSV** |
| 5 | Wants profit | Misleading numbers | Shown only when costing is enabled (D-01), with incomplete-cost flags |

## 4. UX decisions

| ID | Decision | Why | Spec |
|---|---|---|---|
| UXD-01 | Role start pages: Kasir → Kasir; Admin Operasional → the operational Beranda (W-12A); Owner → the executive Beranda (W-12) | No hunting for the main job; never one dashboard for every role | §5.1 |
| UXD-02 | One scan field per screen; scan adds, typing searches | One mental model everywhere | §9.1 |
| UXD-03 | Undo instead of confirmation for harmless edits | Fewer interruptions, mistakes still reversible | §9.3 |
| UXD-04 | Only explicit actions commit; a scanner never commits | Prevents accidental sales and postings | §9.2 |
| UXD-05 | Smart defaults: last float, quick-cash amounts, refund method, restock default, supplier suggestions, today's date | Fewer fields to think about | §9, BR-11 |
| UXD-06 | After a completed sale, the next scan starts the next sale | Zero clicks between customers | §9.1 IS-16 |
| UXD-07 | Approval by an approver's PIN (Admin Operasional or Owner) on the requester's device | Control without swapping sign-ins | BR-25 |
| UXD-08 | Register unknown barcodes where they are scanned; a product saved without a price waits for one | Go-live day has many unknown items; prices stay controlled | IS-11, R6 |
| UXD-09 | Work is never lost: device drafts (cart, receiving, issue), server drafts (counts), idempotent retry | Interruptions are normal at a counter and in a storeroom | §9.5 |
| UXD-10 | Blind cash count and blind stock count; first counts kept | Honest numbers | BR-09, BR-16 |
| UXD-11 | Beranda by role: the Owner's figures and attention list, the Admin Operasional's work queues and next actions; every number drills down | Meaningful, not vanity charts | SCR-HOME (W-12, W-12A) |
| UXD-12 | Packs on scan and entry with visible conversion | Matches how goods arrive | BR-02 |
| UXD-13 | Hide what is unavailable (feature off, no permission); disable only temporary blockers and show the reason beside the control | No dead buttons or placeholders | §9.4 |
| UXD-14 | Temporary passwords issued by the Owner; no email flows | No mail service, Rp0 | BR-24 |
| UXD-15 | Price guard at checkout: never charge a price different from the one shown | Customer trust | RC-08 |
| UXD-16 | Setup checklist on Beranda until the outlet is ready; each item only for the role that can do it | The Owner and Admin Operasional know what is left | SCR-HOME |
| UXD-17 | Large tabular numerals for total, change and differences, always with a text label | Readable at arm's length, not color-only | §10.2 |
| UXD-18 | Receipt code on receipts; scanning it opens the sale | Fast reprint, void and return | PR-02 |

## 5. Information architecture and navigation

### 5.1 Menu and start page by role

Menu items appear only when the user holds the permission ([contracts/permissions.json](../contracts/permissions.json)); seven top-level items at most (COMMON-STANDARD §5.3).

| Menu (route) | Kasir | Admin Operasional | Owner |
|---|---|---|---|
| Beranda (`dashboard`) | – | start: operational (W-12A) | start: executive (W-12) |
| Kasir (`pos.index`) | start | ✓ (covers the counter) | ✓ |
| Transaksi (`sales.index`, tab Shift `shifts.index`) | own | ✓ | ✓ |
| Stok (`stock.index`) | – | ✓ | ✓ |
| Produk (`products.index`) | – | ✓ | ✓ |
| Laporan (`reports.index`) | – | ✓ without cost and profit | ✓ |
| Pengaturan (`admin.index`) | – | – | ✓ |

The three roles and their permissions are in [permissions.json](../contracts/permissions.json); the UI labels are exactly **Owner**, **Admin Operasional** and **Kasir** (COMMON-STANDARD §4).
- **Owner:** every permission: the executive Beranda, financial and operational reports, products and stock, users, outlet settings and the audit log.
- **Admin Operasional:** the day's operations: products, categories, photos, barcodes and selling prices; receiving, issuing and counts; shift and sale supervision with PIN approvals; operational reports; the Kasir screen when covering the counter. Never users, settings, the audit log or cost and profit figures (R2).
- **Kasir:** the Kasir screen with scanning, cart, payment and receipts in an own shift; own sales and reprints (R-VIEW).

**Groups and sub-items** (sidebar from 1280 px, rail flyouts from 768 px and the drawer on phones; SHELL-NAV-SUB). Each sub-item is shown only with its route permission; the parent opens its hub page.

| Group | Sub-items (route) |
|---|---|
| Transaksi | Penjualan (`sales.index`), Shift (`shifts.index`) |
| Stok | Ringkasan stok (`stock.index`), Terima barang (`stock.receive.create`), Keluarkan barang (`stock.issue.create`), Hitung stok (`stock.counts.index`), Riwayat dokumen (`stock.documents.index`) |
| Produk | Daftar produk (`products.index`), Kategori (`categories.index`), Impor produk (`products.import.create`, P2) |
| Laporan | One entry per report tab (RPT-TAB, BR-30) |
| Pengaturan | Outlet & struk (`admin.outlet.edit`), Metode pembayaran (`admin.payment-methods.index`), Satuan (`admin.units.index`), Pengguna (`admin.users.index`), Log aktivitas (`admin.audit.index`), Backup & pemulihan (`admin.backup.index`, Owner only) |

**Phone bottom navigation** (< 768 px; SHELL-BOTTOM-NAV). Shown on hub, list and detail pages; hidden on task screens with a sticky action bar and while the on-screen keyboard is open.

| Role | Destinations |
|---|---|
| Kasir | None: two destinations, so the top app bar menu is enough |
| Admin Operasional | Beranda · Stok · Produk · Transaksi · Menu |
| Owner | Beranda · Transaksi · Stok · Laporan · Menu |

Feature switches hide their UI completely: discount (`KASIR_DISCOUNT`, D-04), costing and profit (`KASIR_COSTING`, D-01), outlet switcher (only when the user has more than one outlet, D-02). NEXT/OUT capabilities in [01 §4](01-PRODUCT.md#4-capability-inventory-and-classification) have no menu, button or placeholder.

### 5.2 Shell (SCR-SHELL)
The shell follows [COMMON-STANDARD §5.3](../COMMON-STANDARD.md#53-navigation). Kasir specifics:
- **From 768 px:** the canvas frame with the page in the white inset panel. The sidebar holds the logo lockup (the wordmark until D-10), the outlet switcher (only with several outlets, D-02), the **Cari…** trigger of Pencarian Cepat (§5.3), the groups of §5.1 and the account block. It is a 64 px icon rail with tooltips and flyout groups up to 1279 px and the 240 px sidebar from 1280 px; the Kasir screen opens with the rail.
- **Phones (< 768 px):** a top app bar with the page title, the context chip (the shift chip while the user has an own shift open or waiting to close, otherwise the outlet when there are several) and the search button, and no avatar. The menu button shows only on screens without bottom navigation; elsewhere the bottom bar's **Menu** opens the drawer. On the bottom navigation's own destinations the logo lockup (the wordmark until D-10) replaces the title. The drawer shows the groups of §5.1 with the account block at its foot. Bottom navigation per role (§5.1). Task screens (Kasir, Terima, Keluarkan, Hitung, Tutup shift, Retur and forms) show their sticky action bar instead.
- **Outlet scope:** with several outlets (D-02, P2) a user assigned to more than one outlet may choose **Semua outlet** on Beranda and Laporan; selling and stock screens always work in one outlet.
- **Shift chip:** "Shift buka" / "Belum buka shift" / "Menunggu tutup" (COUNTED); opens **Ringkasan shift**, **Kas masuk**, **Kas keluar**, **Tutup shift**. On the Kasir screen it sits in the page header for every selling role; elsewhere it shows only while the user's own shift is open or waiting to close, so the Owner's and Admin Operasional's pages stay free of it.
- **Account menu:** Akun saya, PIN persetujuan (approvers), Perangkat ini, Keluar.
- **Offline banner:** "Tidak ada koneksi. Anda tetap bisa scan; pembayaran dan penyimpanan menunggu koneksi." when the browser reports offline or requests fail.

### 5.3 Pencarian Cepat (SCR-CMDK)
Built on shadcn Command as [COMMON-STANDARD §5.4](../COMMON-STANDARD.md#54-component-patterns-shadcnui-based) describes; actions CMDK-* and the `search` route are in [actions.json](../contracts/actions.json).

| Group | Content (only what the role may open) | Opens |
|---|---|---|
| Navigasi | The pages and sub-items of §5.1, Akun saya and Perangkat ini; before typing, the role's frequent pages | The page |
| Tindakan | Tambah produk, Terima barang baru, Mulai hitung stok, Tambah pengguna, Cetak ulang struk | The page or form only; nothing is committed, voided or refunded from the palette |
| Produk | Name, code or barcode, with the thumbnail, price and stock of the active outlet (`products.view`, so never for Kasir) | Ubah produk with `products.manage`, otherwise the stock card |
| Penjualan | Sale or return number (Kasir: own sales, or any sale by its exact number) | The sale |
| Dokumen stok | TB, BK and SO numbers (`stock.view`) | The document |

Navigasi and Tindakan are filtered on the client from the user's permissions. Records come from `search` after 2 characters and a 250 ms debounce, at most 5 per group with the group total; the Produk group adds *Lihat semua di Produk* when there are more (sales and stock documents are found by number, and their lists filter by date and type instead). A focused scan field (Kasir, Terima, Keluarkan, Hitung, Stok, Produk) keeps Ctrl+K from opening the palette, so a scanner burst is never lost, and Esc returns focus to it.

## 6. Screen inventory

Route names are the contract keys in [actions.json](../contracts/actions.json); its `routes` map is authoritative for method, path, permission and handler, and this table only orients. P1/P2 follow [01 §4](01-PRODUCT.md#4-capability-inventory-and-classification).

| ID | Screen (UI title) | Route → path | Access | Purpose and primary action | P |
|---|---|---|---|---|---|
| SCR-SHELL | Kerangka aplikasi | layout | signed in | Navigation, outlet, shift chip, Pencarian Cepat trigger, account menu, offline banner | P1 |
| SCR-CMDK | Pencarian Cepat (dialog; full-screen sheet on phones) | `search` → /search | signed in | Navigasi, Tindakan and authorized records (§5.3) | P1 |
| SCR-LOGIN | Masuk | `login` → /login | guest | Username + password → **Masuk** | P1 |
| SCR-2FA-CHALLENGE | Verifikasi dua langkah | `two-factor.login` → /two-factor-challenge | pending 2FA | Code or recovery code | P1 |
| SCR-PWD-REQUIRED | Buat kata sandi baru | `password.required.edit` → /password/required | must change password | New password → **Simpan** | P1 |
| SCR-HOME | Beranda | `dashboard` → /dashboard | reports.view | Composed by role (permissions.json `start_pages`). Owner, executive (W-12): period presets, KPI strip with comparisons, sales trend, attention list, payment or category mix, best sellers with thumbnails, open shifts, latest sales. Admin Operasional, operational (W-12A): work queues with counts, quick actions, open shifts, latest stock documents. Setup checklist (P2) | P1 |
| SCR-POS | Kasir | `pos.index` → /pos | pos.sell | Open shift, scan, catalog grid with photos and category chips, cart (a sheet on phones), **Bayar** | P1 |
| SCR-POS-PAY | Pembayaran (dialog) | `pos.checkout` | pos.sell, open shift | Methods, cash, change → **Selesaikan pembayaran** (split P2) | P1 |
| SCR-POS-DISCOUNT | Diskon (dialog) | client + `approvals.store` | pos.discount or approval | Rp/% → **Terapkan** | P2 |
| SCR-CASHMOVE | Kas masuk/keluar (dialog) | `shifts.cash-movements.store` | shift.own | Amount, reason → **Simpan** | P1 |
| SCR-QREG | Daftarkan barcode (dialog) | `products.quick-store` | products.manage (+ price) or approval | New product, attach barcode, or set missing price | P2 |
| SCR-APPROVAL | Perlu persetujuan (dialog) | `approvals.store` | per approval map | Choose approver → PIN | P1 |
| SCR-SHIFT-CLOSE | Tutup shift | `shifts.close.edit` → /shifts/{shift}/close | own shift or shift.manage | Blind count → result → **Tutup shift** (denominations P2) | P1 |
| SCR-SHIFTS | Shift (tab of Transaksi) | `shifts.index` → /shifts | shift.own (own) or shift.manage | Shift list | P1 |
| SCR-SHIFT | Detail shift | `shifts.show` → /shifts/{shift} | own or shift.manage | Totals, movements, counts → **Cetak rekap** | P1 |
| SCR-SALES | Transaksi | `sales.index` → /sales | pos.sell (own) or sales.view_all | Find by receipt code or number; numbered list | P1 |
| SCR-SALE | Detail transaksi | `sales.show` → /sales/{number} | R-VIEW | **Cetak ulang**, **Retur**, **Batalkan transaksi** | P1 |
| SCR-RETURN | Retur | `sales.returns.create` → /sales/{number}/return | sales.return or approval | Lines, reason, restock, refund → **Simpan retur** | P1 |
| SCR-STOCK | Stok | `stock.index` → /stock | stock.view | Action hub, numbered balances with thumbnails, filters | P1 |
| SCR-STOCK-ITEM | Kartu stok | `stock.items.show` → /stock/items/{product} | stock.view | Balance and ledger | P1 |
| SCR-RECEIVE | Terima barang | `stock.receive.create` → /stock/receive | stock.receive | Scan lines → **Simpan penerimaan** (packs P2) | P1 |
| SCR-ISSUE | Keluarkan barang | `stock.issue.create` → /stock/issue | stock.issue | Reason (with *Retur ke pemasok*: **No. penerimaan**, preset by DOC-SUPPLIER-RETURN), lines → **Simpan pengeluaran** | P1 |
| SCR-COUNTS | Hitung stok | `stock.counts.index` → /stock/counts | stock.count | Drafts and history → **Mulai hitung** | P1 |
| SCR-COUNT | Lembar hitung | `stock.counts.show` → /stock/counts/{count} | stock.count | Count → **Tinjau selisih** → **Posting penyesuaian** | P1 |
| SCR-DOCS | Riwayat dokumen stok | `stock.documents.index` → /stock/documents | stock.view | TB/BK/SO list | P1 |
| SCR-DOC | Detail dokumen | `stock.documents.show` → /stock/documents/{number} | stock.view | Lines and effects; a posted receipt offers **Retur ke pemasok** and **Batal penerimaan** (Owner, or Owner PIN); links between a receipt and the BKs that cancel it or return its goods (KASIR-GAP-002) | P1 |
| SCR-PRODUCTS | Produk | `products.index` → /products | products.view | Search/scan, filters (category, status, without price, without photo), sort, numbered rows with thumbnails and **Nonaktifkan / Aktifkan** per row (with Urungkan; refused while the product holds stock) → **Tambah produk** | P1 |
| SCR-PRODUCT-FORM | Tambah/Ubah produk | `products.create`, `products.edit` | products.manage | Photo, fields, barcodes, packs (P2), **+ Kategori baru** under Kategori (a dialog that saves and selects the category, keeping every typed value; P2), **Cetak label** (P2), **Lihat kartu stok** (stock.view) → **Simpan** | P1 |
| SCR-CATEGORIES | Kategori | `categories.index` → /categories | categories.manage | Add, rename, deactivate | P1 |
| SCR-IMPORT | Impor produk | `products.import.create` → /products/import | products.import | Template → upload → preview → **Impor** | P2 |
| SCR-REPORTS | Laporan | `reports.index` → /reports | reports.view | Period, tabs (CSV and print P2) | P1 |
| SCR-ADMIN | Pengaturan | `admin.index` → /admin | settings.manage, users.manage or audit.view | Settings hub | P1 |
| SCR-ADMIN-OUTLET | Outlet & struk | `admin.outlet.edit` → /admin/outlet | settings.manage | Outlet data, receipt text, negative-stock policy | P1 |
| SCR-ADMIN-PAY | Metode pembayaran | `admin.payment-methods.index` → /admin/payment-methods | settings.manage | Add, rename, order, deactivate | P1 |
| SCR-ADMIN-UNITS | Satuan | `admin.units.index` → /admin/units | settings.manage | Add, rename, decimals allowed | P1 |
| SCR-USERS | Pengguna | `admin.users.index` → /admin/users | users.manage | List → **Tambah pengguna** | P1 |
| SCR-USER-FORM | Tambah/Ubah pengguna | `admin.users.create`, `admin.users.edit` | users.manage | Role, outlets, reset password, deactivate | P1 |
| SCR-AUDIT | Log aktivitas | `admin.audit.index` → /admin/audit | audit.view | Filtered audit list | P1 |
| SCR-BACKUP | Backup & pemulihan | `admin.backup.index` → /admin/backup | backup.manage (Owner only) | Status cards, **Buat backup sekarang**, history with transfer stages, save to an external drive, check a file, warnings ([09 §7, §11](09-DATA-PROTECTION.md#11-screen-pengaturan--backup--pemulihan-scr-backup)) | P1 |
| SCR-BACKUP-KEY | Kunci backup | `admin.backup.key.edit` → /admin/backup/key | backup.manage | Recovery code shown once, written on paper, three groups retyped ([09 §6.2](09-DATA-PROTECTION.md#62-encryption)) | P1 |
| SCR-RECOVERY | Pemulihan data | `admin.recovery.show` → /admin/recovery/{request} | backup.manage | Choose a package, code, summary and what will be lost, **Uji pemulihan** or **Pulihkan sekarang**, progress ([09 §9](09-DATA-PROTECTION.md#9-recovery)) | P1 |
| SCR-MAINTENANCE | Sedang memulihkan data | `recovery.status` → /pemulihan | public | Generic progress while a recovery runs; no business data | P1 |
| SCR-ACCOUNT | Akun saya | `profile.edit`, `user-password.edit`, `pin.edit`, `two-factor.show` | signed in | Name, password, PIN, 2FA | P1 |
| SCR-DEVICE | Perangkat ini | `device.test` → /settings/device | signed in | Scanner and printer settings and tests | P1 |
| SCR-PRINT | Print views | `sales.receipt`, `returns.receipt`, `shifts.print`, `device.test-receipt`, `products.labels` (P2) | as source record | Thermal 58/80 mm output; labels also on A4 | P1 |
| SCR-ERROR | Halaman error | — | — | 403, 404, 419, 429, 500, 503 with next step | P1 |

## 7. Layout and responsive behavior

Breakpoints, reflow, data lists, forms, responsive dialogs, sticky action bars, targets and safe areas follow [COMMON-STANDARD §5.2–§5.4](../COMMON-STANDARD.md#52-breakpoints) and §6.6. Each screen is designed at 360×800 first, then verified at 320, 768, 1024, 1280 and 1920 px and at 200 % zoom. Kasir specifics:

- **Kasir:** from 768 px = catalog column (scan field, category chips, product grid with photos) + cart column (320 px, 400 px from 1280 px: lines, total, **Bayar**); phones = one column (scan field, chips, two-column product grid) with a sticky bottom bar (cart button with the item count and total, **Bayar**), and the cart opens as a bottom sheet (POS-CART-SHEET). Scanning stays the fastest path; the grid serves items without a barcode and browsing.
- **Lists:** product, stock and record lists start with the **No.** column, then the photo thumbnail where records have photos (32 px in desktop and tablet tables, 40 px in phone rows); phone rows lead with `1.` (COMMON-STANDARD §5.4, §3.7).
- **Entry screens (Terima, Keluarkan, Hitung):** one column, max 720 px, line editors inline, sticky bottom bar with totals and the commit button.
- **Cart steppers** are 44 px on phones and touch screens (coarse pointer) and 32 px with a mouse (compact density, COMMON-STANDARD §6.6).
- **Long content:** product names wrap to two lines, then ellipsis with the full name in the line editor; codes use `overflow-wrap: anywhere`; money values never truncate.
- **Grouping:** space first, then surfaces; cards only for the POS summary, dialogs and Beranda figure groups.

## 8. Wireframes (low fidelity)

Sample data is synthetic. Layout and hierarchy are authoritative; visual polish follows COMMON-STANDARD §6–§7 and section 10. Phone layouts come first; desktop variants follow where the layout differs.

**W-01 Kasir — phone (360×800).** The grid shows the active, sellable, priced products of the chosen category (POS-CATEGORY), each with its photo or the placeholder, price, stock state and the quantity already in the cart; a tap adds one (POS-CATALOG-ADD). Empty cart: the bar reads "Keranjang kosong" and **Bayar** is disabled; the scan field hint reads "Scan barang pertama. Ketik 3* lalu scan untuk 3 barang." No bottom navigation: the sticky cart bar owns the bottom edge.
```text
+--------------------------------------+
| =  Kasir             (Shift buka v)  |
| [ |||  Barcode, kode, atau nama    ] |
| (Semua) (Kertas) (Alat tulis) (Map)  |
+--------------------------------------+
| +---------------+  +---------------+ |
| |   [ foto ]    |  |   [ ikon ]    | |
| | Pulpen gel    |  | Spidol        | |
| | hitam         |  | permanen hitam| |
| | Rp 4.500      |  | Rp 9.500      | |
| | Stok 260 pcs  |  | Menipis 22 pcs| |
| | di keranjang 3|  |               | |
| +---------------+  +---------------+ |
+--------------------------------------+
| (keranjang) 4 barang · lihat  ^      |
| Rp 23.000                 [ Bayar ]  |
+--------------------------------------+
Keranjang (bottom sheet, POS-CART-SHEET)
+--------------------------------------+
| Keranjang · 4 barang [Kosongkan] [v] |
| [f] Pulpen gel hitam          13.500 |
|     4.500 / pcs  [-]  3  [+]    [x]  |
| [f] Spidol permanen hitam      9.500 |
|     9.500 / pcs  [-]  1  [+]    [x]  |
| [+ Diskon]           Total Rp 23.000 |
+--------------------------------------+
```

**W-02 Kasir — desktop (icon rail collapsed).** Catalog column with the scan field, category chips and a grid of cards; cart column with 48 px photos on the lines, the total and **Bayar**. Scanning and the grid add to the same cart.
```text
+--+----------------------------------------------+------------------------+
|[]| Kasir · Toko Pusat                            (Shift Siang · Rina v)  |
|  +----------------------------------------------+------------------------+
|[]| Scan barcode atau cari produk (F2)           | Keranjang · 4 barang   |
|  | [ |||  Barcode, kode, atau nama            ] | [f] Pulpen gel  13.500 |
|[]| (Semua) (Kertas) (Alat tulis) (Map)          |     [-] 3 [+]    [x]   |
|  | +----------+ +----------+ +----------+       | [f] Spidol       9.500 |
|[]| | [ foto ] | | [ ikon ] | | [ foto ] |       |     [-] 1 [+]    [x]   |
|  | | Pulpen   | | Spidol   | | Map folio|       |------------------------|
|  | | Rp 4.500 | | Rp 9.500 | | Rp 3.500 |       | Subtotal        23.000 |
|  | | Stok 260 | | Menipis  | | Stok 140 |       | [+ Diskon]             |
|  | +----------+ +----------+ +----------+       | Total       Rp 23.000  |
|  | ! 1 barang belum terdaftar          [Lihat]  | [     Bayar (F9)     ] |
|  |                                              | [Kosongkan]            |
+--+----------------------------------------------+------------------------+
```

**W-03 Pembayaran (dialog).** Split payment: "+ Tambah metode lain" adds a row per method with an optional reference; the cash row shows its change; "Sisa tagihan" must reach Rp 0.
```text
+------------------------------------------------------+
| Pembayaran                                       [x] |
| Total tagihan                            Rp 125.000  |
|( Tunai )( QRIS )( Transfer )( Debit )( Kartu kredit )|
|                                                      |
| Uang diterima                                        |
| [ Rp 150.000                                       ] |
| [Uang pas] [130.000] [140.000] [150.000] [200.000]   |
|                                                      |
| Kembalian                                 Rp 25.000  |
| + Tambah metode lain                                 |
|------------------------------------------------------|
| [Kembali]       [ Selesaikan pembayaran  Ctrl+Enter ]|
+------------------------------------------------------+
```

**W-04 Transaksi selesai (replaces the cart until the next action)**
```text
+------------------------------------------------------+
|                (v) Transaksi selesai                 |
|                  LTS1-261205-0007                    |
|                      Kembalian                       |
|                      Rp 25.000                       |
|    Struk dikirim ke printer.        [Cetak ulang]    |
|    [ Transaksi baru ]      atau langsung scan        |
+------------------------------------------------------+
```

**W-05 Kasir without an open shift; stale-shift variant**
```text
+------------------------------------------------------+
| Buka shift untuk mulai berjualan                     |
| Uang di laci sekarang (modal awal)                   |
| [ Rp 200.000 ]   Sama dengan modal shift terakhir.   |
| [ Buka shift ]                                       |
+------------------------------------------------------+
| ! Shift ini dibuka sejak 04 Desember 2026, 08:02.    |
|   Jika uang laci sudah disetor, tutup shift dulu.    |
|   [Tutup shift]   [Lanjutkan]                        |
+------------------------------------------------------+
```

**W-06 Tutup shift — steps 1, 2, 3**
```text
+------------------------------------------------------+
| < Tutup shift                    Rina · buka 08:02   |
| (1) Hitung uang  -  2 Cocokkan  -  3 Selesai         |
| Hitung semua uang tunai di laci.                     |
| Total uang di laci   [ Rp 1.240.000              ]   |
| v Hitung per pecahan                                 |
|   100.000 x [ 8 ]    800.000                         |
|    50.000 x [ 6 ]    300.000     ... 500 / 200 / 100 |
|------------------------------------------------------|
| [Kembali berjualan]                     [ Lanjut ]   |
+------------------------------------------------------+
| (v) Hitung uang  -  (2) Cocokkan  -  3 Selesai       |
| Seharusnya di laci                      1.245.000    |
| Hasil hitung                            1.240.000    |
| Selisih                         Kurang      5.000    |
| Catatan selisih (wajib)  [                       ]   |
| Non-tunai: QRIS 350.000 · Debit 120.000              |
| [Hitung ulang]  [Kembali berjualan]  [ Tutup shift ] |
+------------------------------------------------------+
| (v) Shift ditutup 16.05 · selisih kurang Rp 5.000    |
| [ Cetak rekap ]   [ Keluar ]   [Buka shift baru]     |
+------------------------------------------------------+
```

**W-07 Perlu persetujuan (dialog)** — locked approvers are listed disabled with "terkunci sampai 14:47".
```text
+------------------------------------------------------+
| Perlu persetujuan                                [x] |
| Batalkan transaksi LTS1-261205-0007 (Rp 25.000)      |
| Pilih penyetuju                                      |
| ( ) Sari · Admin Operasional  ( ) Andi · Owner       |
| PIN Sari                                             |
| [ * * * * _ _ ]                                      |
| PIN salah. Sisa 4 percobaan.                         |
| [Kembali]                               [ Setujui ]  |
+------------------------------------------------------+
```

**W-08 Daftarkan barcode (dialog).**
- **Price:** required on the Kasir screen, so the product sells at once. From Terima and Hitung it is optional, with the helper "Kosongkan bila harga jual belum diketahui."; a product saved without a price waits on the operational Beranda.
- **Jumlah di toko sekarang** (Kasir screen only, BR-32): required, ≥ 1, and defaults to the pending multiplier or 1. Its helper reads "Hitung barang ini di rak dan yang dibawa pelanggan; menjadi stok awal produk." It is posted as the product's opening count.
- **Kasir:** the button reads "Simpan (perlu persetujuan)".
- **Second tab:** searches a product and offers **Tambahkan barcode**.
- **Unpriced product:** the same dialog in "Isi harga" mode.
```text
+------------------------------------------------------+
| Barcode 8991234567890 belum terdaftar            [x] |
| ( Produk baru )( Tambahkan ke produk lain )          |
| Nama produk          [                           ]   |
| Harga jual           [ Rp          ]  Satuan [pcs v] |
| Jumlah di toko sekarang [ 1 ]      (Kasir screen)    |
| Kategori (opsional)  [ Pilih kategori          v ]   |
| [Kembali]                    [ Simpan & tambahkan ]  |
+------------------------------------------------------+
```

**W-09 Stok — phone hub (Admin Operasional).** Rows lead with the No. and the 40 px photo thumbnail. Stok is a destination of the bottom navigation, so the top app bar shows the logo and no menu button (§5.2).
```text
+--------------------------------------+
| [Logo]                           (Q) |
| [Terima barang] [Keluarkan] [Hitung] |
| Scan atau cari produk                |
| [ |||                        Ketik ] |
| (Semua) (Menipis 7) (Minus 2) (Habis)|
|--------------------------------------|
| 1. [f] Pulpen gel hitam    260 pcs   |
|        min 60                        |
| 2. [f] Spidol permanen  !   22 pcs   |
|        min 24 · menipis              |
| Riwayat dokumen  >                   |
+--------------------------------------+
| Beranda  Stok  Produk Transaksi Menu |
+--------------------------------------+
```

**W-10 Terima barang — phone**
```text
+--------------------------------------+
| < Terima barang      Draf tersimpan  |
| Pemasok (opsional)  [ Pemasok A   v ]|
| No. surat jalan     [             ]  |
| Scan atau cari produk                |
| [ |||                        Ketik ] |
|--------------------------------------|
| Pulpen gel hitam                [x]  |
| Jumlah [ 2 ] [ Dus (12) v ] = 24 pcs |
| Harga beli per Dus [ 42.000 ]        |
|                           84.000     |
| Spidol permanen hitam           [x]  |
| Jumlah [ 10 ] [ pcs v ]              |
| Harga beli per pcs [ 7.000 ]         |
|                           70.000     |
+--------------------------------------+
| 2 produk · 34 pcs · Rp 154.000       |
| [      Simpan penerimaan       ]     |
+--------------------------------------+
```

**W-11 Hitung stok — counting and review**
```text
+--------------------------------------+
| < Hitung stok SO-LTS1-261205-0001    |
| Tersimpan 14:20                      |
| Scan barang yang dihitung            |
| [ |||                        Ketik ] |
| Pulpen gel hitam   Dihitung [ 47 ]   |
| Spidol permanen    Dihitung [  3 ]   |
| 2 dihitung · 45 belum dihitung  >    |
+--------------------------------------+
| [Batalkan hitungan] [Tinjau selisih] |
+--------------------------------------+
| Produk            Sistem Hitung Beda |
| Pulpen gel hitam      48     47   -1 |
| Spidol permanen        3      3    0 |
| 1 produk berubah. Produk yang tidak  |
| dihitung tidak diubah.               |
| [Kembali]  [ Posting penyesuaian ]   |
+--------------------------------------+
```

**W-12 Beranda — executive, phone (Owner).** The period presets (Hari ini, 7 hari, 30 hari) and the outlet scope set every figure. The KPI strip shows Penjualan bersih, Transaksi, Rata-rata per transaksi and Selisih kas, each with its comparison to the baseline of [03 §9](03-DATABASE.md#9-report-sources) and a link to its page. **Perlu perhatian** lists the exceptions, most serious first (HOME-ATTN-*); stock items are per outlet. Then come the net-sales trend (per hour for Hari ini, per day otherwise; the comparison period as a line; the running hour or day hatched and marked not final; a tooltip and a table alternative), **Komposisi penjualan** (Metode bayar or Kategori, adding up to Penjualan bersih), **Produk terlaris** (top five with thumbnails), **Shift berjalan** with the expected cash, and **Transaksi terakhir**. The setup checklist (P2) sits above the figures until it is complete. Loading shows skeletons after 300 ms; a period without sales says *Belum ada penjualan hari ini.* and offers **Lihat 7 hari terakhir**. Beranda is a destination of the bottom navigation, so the top app bar shows the logo instead of the title (§5.2); (Q) opens Pencarian Cepat, and the account menu sits at the foot of the drawer that **Menu** opens.
```text
+--------------------------------------+
| [Logo]          (Semua outlet v) (Q) |
|--------------------------------------|
| Beranda                              |
| Hari ini · s.d. 14:35 WIB            |
| [Hari ini] [7 hari] [30 hari]        |
| Penjualan bersih   | Transaksi       |
| Rp 3.075.500       | 52              |
| +5,2% vs kemarin   | +3 vs kemarin   |
|--------------------+-----------------|
| Rata-rata          | Selisih kas     |
| Rp 60.433          | -Rp 5.000       |
| -0,4% vs kemarin   | 1 shift ditutup |
|--------------------------------------|
| Perlu perhatian · 5 hal              |
| ! Selisih kas di 1 shift           > |
| ! 1 transaksi dibatalkan           > |
| ! Toko Pusat: 3 produk stok menipis> |
| ! Cabang Utara: 2 produk menipis   > |
| ! 1 produk belum ada harga jual    > |
|--------------------------------------|
| Tren penjualan bersih                |
| [batang per jam + garis kemarin;     |
|  jam berjalan bergaris; tabel]       |
| Komposisi  [Metode bayar] [Kategori] |
| Produk terlaris  1. [f] Kertas HVS A4|
| Shift berjalan · Transaksi terakhir  |
+--------------------------------------+
| Beranda Transaksi Stok Laporan Menu  |
+--------------------------------------+
```

Desktop variant (from 1024 px): one 12-column grid; the KPI strip spans the width as one divided band; from 1440 px the trend chart takes 8 columns with **Perlu perhatian** in the other 4, and **Produk terlaris**, **Komposisi penjualan** and **Shift berjalan** take 4 columns each; between 1024 and 1439 px the trend chart takes 7 columns and **Perlu perhatian** 5, **Produk terlaris** and **Komposisi penjualan** take 6 each and **Shift berjalan** spans the row with its shifts side by side; **Transaksi terakhir** is a numbered table across the width. The panels of one row share its height. Tablets use two columns.

**W-12A Beranda — operational, phone (Admin Operasional).** The start page of Admin Operasional leads with the day's work and never shows the Owner's KPI strip, trend chart or sales mix (COMMON-STANDARD §5.4). There is no period toolbar: the queues show the current state of the active outlet, and voids and cash differences count today.
- **Pekerjaan hari ini** lists the work queues, most urgent first, each a count that opens its filtered list: counts waiting for posting (HOME-ATTN-COUNT), negative and low stock (HOME-ATTN-NEG, HOME-ATTN-LOW), products without a selling price or a photo (HOME-ATTN-UNPRICED, HOME-OPS-NOPHOTO), and for supervision cash differences and voids (HOME-ATTN-CASH, HOME-ATTN-VOIDS). An empty queue is left out; with every queue empty the panel says *Semua pekerjaan hari ini beres.*
- **Tindakan cepat** offers **Terima barang** (the one filled button), **Keluarkan barang**, **Hitung stok** and **Tambah produk** (HOME-OPS-ACTION).
- Then **Shift berjalan** (HOME-OPEN-SHIFT; the expected cash only once the shift is counted, BR-09) and **Dokumen stok terakhir**, the latest five TB, BK and SO documents (HOME-OPS-DOCS).
- The setup checklist (P2) shows the items this role can do. Beranda is a destination of the bottom navigation, so the top app bar shows the logo (§5.2).
- **Setup checklist rules (CAP-49, HOME-SETUP).** Both compositions show **Persiapan outlet** above their content while a step the user can do is open. A step is ticked from real data: *Outlet & struk* when the outlet has an address; *Pengguna* when an active Kasir is assigned to the outlet; *Produk* when an active sellable product has a price; *Stok awal* when a stock document is posted at the outlet; *Tes scanner & printer* when this browser passed the scanner test and printed the test receipt (device flags `kasir.setup.v1`, never sent to the server). The panel disappears when all its steps are ticked.
- **Report export and print (CAP-52).** **Unduh CSV** downloads the open tab, period and outlet as UTF-8 with BOM and `;` separators; money is an integer in rupiah (`12000`, no separator or decimals), quantities use a decimal comma, instants are WIB, and text cells that start with `= + - @` get a leading apostrophe. **Cetak** prints with a print stylesheet that hides the shell, tabs and period controls. A list longer than the screen shows (500 rows; 1.000 on Stok) is cut with the note *Menampilkan N dari M …. Unduh CSV untuk daftar lengkap.*; every figure and total still counts all rows, and the CSV holds every row (KASIR-DEF-008).
- **Second Kasir tab (RC-09).** The second tab shows the notice instead of the register, so nothing in it can be scanned or edited; **Pakai tab ini** mounts the register there with the cart from `localStorage` and the first tab shows the notice in turn.
```text
+--------------------------------------+
| [Logo]                           (Q) |
|--------------------------------------|
| Beranda                              |
| Hari ini, 05 Desember 2026           |
|--------------------------------------|
| Pekerjaan hari ini · 7 hal           |
| ! Hitung stok menunggu posting     > |
| ! 2 produk stok minus              > |
| ! 7 produk stok menipis            > |
| ! 1 produk belum ada harga jual    > |
| ! 4 produk belum ada foto          > |
| ! Selisih kas di 1 shift           > |
| ! 1 transaksi dibatalkan           > |
|--------------------------------------|
| Tindakan cepat                       |
| [Terima barang]  [Keluarkan barang]  |
| [Hitung stok]    [Tambah produk]     |
|--------------------------------------|
| Shift berjalan                       |
| Shift Siang · Rina sejak 08:02     > |
| Kas seharusnya tampil setelah kas    |
| shift ini dihitung.                  |
|--------------------------------------|
| Dokumen stok terakhir                |
| TB-LTS1-261205-0003 · 12 baris     > |
+--------------------------------------+
| Beranda  Stok  Produk Transaksi Menu |
+--------------------------------------+
```

Desktop variant (from 1024 px): **Pekerjaan hari ini** takes 8 columns as a grid of queue tiles (count, label and the list it opens) with **Tindakan cepat** in the other 4; **Shift berjalan** and **Dokumen stok terakhir** take 6 columns each. The panels of one row share its height. Tablets use two columns.
**W-13 Laporan — desktop.** On phones the tabs become a wrapping chip row, figures stack in two columns, and only the table scrolls inside its container (COMMON-STANDARD §5.2).
```text
+--------------------------------------------------------------------------+
| Laporan                                         [Cetak] [Unduh CSV]      |
| Periode [ Bulan ini v ]  01-12-2026 – 31-12-2026                         |
| [Ringkasan] [Produk] [Pembayaran] [Kasir & shift] [Kas masuk/keluar] [Retur & batal] [Stok] |
|--------------------------------------------------------------------------|
| Penjualan kotor    Diskon      Retur      Penjualan bersih   Transaksi   |
| 98.500.000         1.200.000   350.000    96.950.000         3.512       |
|--------------------------------------------------------------------------|
| Tanggal      Transaksi   Kotor        Diskon      Retur     Bersih       |
| 01-12-2026   118         3.210.000    40.000      0         3.170.000    |
| Total        3.512       98.500.000   1.200.000   350.000   96.950.000   |
+--------------------------------------------------------------------------+
```

**W-14 Tambah produk.** In edit mode the action row adds **Cetak label** (P2, PR-07), which opens a small dialog: Jumlah, Ukuran (58 mm, 80 mm, A4) and Kode. The photo field follows COMMON-STANDARD §5.4 (PF-PHOTO-CAMERA, PF-PHOTO-PICK, PF-PHOTO-REMOVE): **Ambil foto** on phones and tablets, and **Pilih foto**, which reads **Ganti foto** while a photo is shown; **Hapus foto** for a saved photo, then **Urungkan hapus**; **Batalkan foto baru** for a new one. A new photo is shrunk in the browser, shows at once marked "Baru", and is saved with **Simpan**; the helper text is the one of COMMON-STANDARD §3.7.
```text
+------------------------------------------------------+
| < Tambah produk                                      |
| Foto produk                                          |
| [  foto  ]  [Ambil foto]  [Pilih foto]               |
| [ 96 px  ]  JPG, PNG, atau WebP. Foto dikecilkan dan |
|             dikompres otomatis; data lokasi di dalam |
|             foto dihapus.                            |
| Nama produk          [ Pulpen gel hitam          ]   |
| Harga jual           [ Rp 4.500 ]  Satuan [ pcs v ]  |
| Barcode (bisa lebih dari satu)                       |
| [ |||                                      Tambah ]  |
| [8991234567890 x]  [0012345678905 x]                 |
| Kategori [ Alat tulis v ]  Kode produk [ otomatis ]  |
| Stok minimum [ 24 ]   [x] Lacak stok  [x] Bisa dijual|
| > Kemasan (opsional): Dus = [ 12 ] pcs, barcode [ ]  |
| [Kembali]      [Simpan & tambah lagi]    [ Simpan ]  |
+------------------------------------------------------+
```

**W-15 Transaksi — list and detail**
```text
+------------------------------------------------------+
| Transaksi            [Penjualan]  [Shift]            |
| Scan struk atau ketik nomor  [ |||          Ketik ]  |
| [Hari ini v] [Semua kasir v] [Semua status v]        |
| 1. LTS1-261205-0007  14:32  Rina         21.500      |
| 2. LTS1-261205-0005  14:20  Rina 18.000 · Dibatalkan |
+------------------------------------------------------+
| < LTS1-261205-0007 · Selesai                         |
| 05 Desember 2026, 14:32 WIB · Kasir Rina             |
| Pulpen gel hitam   3 x 4.500                13.500   |
| Spidol permanen    1 x 9.500                 9.500   |
| Diskon (disetujui Sari)                     -1.500   |
| Total 21.500 · Tunai 50.000 · Kembalian 28.500       |
| [Cetak ulang]   [Retur]   [Batalkan transaksi]       |
+------------------------------------------------------+
```

**W-16 Masuk.** From 1024 px a split screen: the form on a white panel with the logo lockup, and a restrained photo of stationery on the other side with no text on it; phones and tablets show the form only. Only the username, the password with one show toggle (**Tampilkan** / **Sembunyikan**), "Ingat saya di perangkat ini" and **Masuk**: no Google sign-in, registration, language switch or reset link (COMMON-STANDARD §5.4). A wrong username or password gives one message; throttling states the wait. The 2FA challenge and the forced password change stay separate steps.
```text
+----------------------------------+----------------------------------+
| [logo Latansa]                   |                                  |
|                                  |                                  |
| Masuk ke Kasir Latansa           |                                  |
| Gunakan akun yang dibuat Owner   |        [ foto alat tulis,        |
| untuk Anda.                      |          tanpa teks ]            |
| Username                         |                                  |
| [                             ]  |                                  |
| Kata sandi                       |                                  |
| [                   Tampilkan ]  |                                  |
| [ ] Ingat saya di perangkat ini  |                                  |
| [             Masuk           ]  |                                  |
| Lupa kata sandi? Minta Owner     |                                  |
| membuat kata sandi sementara.    |                                  |
+----------------------------------+----------------------------------+
```

**W-17 Perangkat ini**
```text
+------------------------------------------------------+
| < Perangkat ini                                      |
| Scanner: scan barcode apa saja di kotak ini          |
| [ |||                                            ]   |
| Terbaca 8991234567890 · 13 karakter                  |
| Jeda 6–14 ms · Akhiran Enter · Baca ganda: tidak ada |
| (v) Scanner siap dipakai                             |
| Atur scanner: akhiran Enter, tanpa awalan.           |
| [x] Scanner terpasang (sembunyikan keyboard layar)   |
| Lebar kertas      ( 58 mm )( 80 mm )                 |
| [x] Cetak struk otomatis   [x] Bunyi saat scan       |
| [ Cetak struk uji ]                                  |
+------------------------------------------------------+
```

## 9. Interaction specifications

### 9.1 Scanner input (Kasir specifics)

Rules IS-01…IS-07, IS-09, IS-11, IS-13…IS-15, IS-17…IS-21 and IS-23 are [COMMON-STANDARD §8](../COMMON-STANDARD.md#8-barcode-scanning); `lib/scanner.ts` implements them. IS-22 does not apply: Kasir has no serial-number fields. Kasir adds:

- **Devices (IS-01).** Camera scanning is NEXT (CAP-48).
- **Device settings (IS-02).** **Perangkat ini** stores them in `localStorage` key `kasir.device.v1`: burst gap, "Scanner terpasang", auto-print, paper width, sound. Enter is the only scanner suffix; the device test names any other suffix it detects and asks for Enter.
- **Scan screens (IS-03):** Kasir, Terima, Keluarkan, Hitung, Stok and Produk search, Transaksi lookup, product-form and QREG barcode fields, device test.
- **Lookup (IS-07):** against the catalog preloaded by the screen (§9.9): exact barcode, then exact product code (BR-19). The server fallback is `catalog.lookup`. A code maps to at most one product or pack.
- **IS-08 Result per screen.**

| Screen | Product match | Pack barcode | No match |
|---|---|---|---|
| Kasir | Add 1 (or the multiplier) to that product's line, creating it if absent; lines are per product in base units | Add the pack quantity, toast "+40 pcs (1 Dus)" | IS-11 |
| Terima / Keluarkan | Add the line or +1 in the line's unit | Line unit becomes the pack, +1 pack | Terima: register (QREG, price optional); Keluarkan: error only |
| Hitung | Add the line or +1 counted, quantity field focused for typing the total | + pack quantity | Register (QREG) for users with products.manage, else error |
| Stok / Produk search | Open the stock card / product | Open the product | "Barcode {kode} tidak ditemukan." + **Tambah produk** when permitted; text search: "Tidak ada hasil untuk "{kata}"." + **Hapus pencarian** |
| Transaksi lookup | — | — | Exact sale number, with or without dashes (PR-02) → open the sale, else "Struk tidak ditemukan" |
| Product-form / QREG barcode field | Inline error "Barcode sudah dipakai oleh {produk}" with a link | Same | Add as a barcode chip; Enter never submits the form |

- **Feedback (IS-09):** the live region says "{produk}, jumlah {n}"; sounds follow §9.7.
- **IS-10 Quantity multiplier.** Typing `n*` (n = 1–9999, decimals only for decimal units) before a scan or Enter sets the quantity of the next add; a chip "×n" shows it; Esc clears it.
- **Unknown code on Kasir (IS-11).** Banner "Barcode {kode} belum terdaftar" with actions by permission: **Daftarkan** (QREG; Kasir through the `products.quick_register` approval), **Cari manual**, **Tutup**. The code is kept in a chip "n barang belum terdaftar" until registered, sold through search, or dismissed. A code matching the sale-number pattern offers **Buka transaksi {nomor}** instead.
- **IS-12 Not sellable.** Inactive: "{produk} nonaktif." No price: "{produk} belum punya harga jual." with **Isi harga** (QREG price mode; Kasir via approval). Store supply (not sellable): "{produk} bukan barang jual."
- **Search results (IS-13, IS-14):** name contains or code starts with, at most 20, active products first.
- **IS-16 After payment.** A scan while the payment dialog is open follows IS-15. A scan while the "Transaksi selesai" panel is shown closes it and starts the next sale with that item.
- **Offline (IS-19):** covers the cart and the receiving, issue and count drafts.
- **Tests (IS-20):** UT-SCAN-01 holds the Vitest vectors; E2E-POS-02 covers IS-05…IS-18 in Playwright; devices pass HW-01…HW-06 before readiness is claimed ([06](06-TEST-SECURITY.md)).
- **Codes and labels (IS-21):** products without a manufacturer barcode are scanned by their product code (`P000123`). Labels print from the product form (PR-07, CAP-16, P2). The receipt code (PR-02, P2) is a receipt-specific size, not a label.

### 9.2 Commit safety

Rules CS-01…CS-08 are [COMMON-STANDARD §8](../COMMON-STANDARD.md#8-barcode-scanning). Kasir's **commit actions** create money or stock records: checkout, void, return, open shift, cash in/out, shift count and close, receiving, issue, count posting, quick stock correction, product import. Kasir specifics:

- **Idempotency (CS-04):** the `client_uuid` follows BR-28.
- **Unknown outcome (CS-05):** RC-01; checkout asks `pos.checkout.status`, other commits repeat the idempotent request.
- **Server truth (CS-06):** client values are expectations answered by `PRICE_CHANGED`, `INSUFFICIENT_STOCK`, `SHIFT_NOT_OPEN` or `APPROVAL_REQUIRED`.
- **Labels (CS-08):** "Selesaikan pembayaran", "Simpan penerimaan", "Posting penyesuaian", "Tutup shift".

### 9.3 Confirmation and undo

| Action | Treatment |
|---|---|
| Change quantity, remove a line, clear the cart, remove the discount, remove a receiving/issue/count line | Immediate; toast with **Urungkan** for 6 s |
| Deactivate a product or category | Immediate; toast with **Urungkan** (reactivation is always possible) |
| Checkout, cash in/out, receiving, issue, return | No extra dialog: the payment dialog or entry summary is the review step |
| Close shift, post a count, import | The result or review screen is the confirmation; its primary button names the consequence |
| Void a sale | Confirmation dialog with reason and consequence: "Stok dikembalikan dan uang Rp 25.000 keluar dari laci shift ini. Transaksi tidak dihitung di penjualan." Buttons **Batalkan transaksi** / **Kembali** |
| Cancel a count draft | Confirmation: "Hasil hitung di lembar ini tidak dipakai." **Batalkan hitungan** / **Kembali** |
| Deactivate a user, reset a password | Confirmation stating that sessions end; reset shows the new temporary password once |
| Leave an entry screen with unsaved lines | No prompt: the draft is kept and restored with "Draf dipulihkan" |

### 9.4 States

| State | Pattern |
|---|---|
| Loading | Skeleton rows after 300 ms (no flash for fast loads); buttons show a spinner and an "-ing" label ("Menyimpan…") |
| Empty | Short title + one next action, e.g. "Belum ada transaksi hari ini." + **Buka Kasir**; search empty states name the query and offer **Hapus pencarian** |
| Error | Message beside what failed, saying how to recover; page errors use SCR-ERROR; error toasts stay until dismissed |
| Disabled | Native `disabled` only for temporary blockers, with the reason as visible text beside the control (e.g. under **Bayar**: "Keranjang masih kosong", "Buka shift dulu", "Ada barang dengan stok tidak cukup", "Menunggu koneksi") |
| Success | Polite toast (4 s) for routine saves; commits show a result panel with the document number and next actions |
| Offline | Banner (§5.2); commits wait with "Menunggu koneksi" |

Key states per screen are listed with each action (`ok`, `fail`, `enable`) in [actions.json](../contracts/actions.json).

### 9.5 Recovery

- **RC-01 Unknown commit outcome.** Show "Koneksi terputus. Memeriksa apakah sudah tercatat…", call the status endpoint with the same `client_uuid` (checkout: `pos.checkout.status`; other commits: repeat the request, which is idempotent). Recorded → normal success; not recorded → "Belum tercatat. Coba lagi." with the data intact; status unreachable → keep the lock with **Periksa lagi**. The client gives up waiting after 20 s; the server's lock and statement timeouts are shorter, so "not recorded" is final ([02](02-ARCHITECTURE.md)).
- **RC-02 Validation or conflict.** Keep everything entered; mark the fields or lines; focus the first problem.
- **RC-03 Session expired (401/419).** Sign in again and return to the same page; device drafts are restored.
- **RC-04 Reload or browser closed.** Cart and receiving/issue drafts are restored from `localStorage` (keys per user and outlet: `kasir.cart.v1.{user}.{outlet}`, `kasir.draft.{type}.v1.{user}.{outlet}`); a pending checkout UUID is re-checked on load before the cart can be edited.
- **RC-05 Printer problem.** **Cetak ulang** on the result panel and on the sale; no data impact.
- **RC-06 Approval failure.** Remaining attempts shown; locked approvers disabled with their unlock time; another approver can be chosen; expired approval is requested again.
- **RC-07 Server error (500/503).** "Terjadi kesalahan di server. Data Anda masih aman di layar ini. Coba lagi." with a short reference code; 503 during a deploy says "Aplikasi sedang diperbarui. Coba lagi sebentar." and retries the status check automatically.
- **RC-08 Price changed.** Checkout returns `PRICE_CHANGED` with current prices: lines update and are highlighted, the payment dialog closes, message "Harga {n} barang berubah. Periksa dengan pelanggan, lalu bayar lagi."
- **RC-09 Second Kasir tab (P2).** A second open Kasir tab for the same user and outlet shows "Kasir sudah terbuka di tab lain." with **Pakai tab ini**; the other tab becomes read-only, so carts never overwrite each other.

### 9.6 Keyboard

Kasir uses F2, Esc and Ctrl+Enter from the shared keyboard map ([COMMON-STANDARD §5.4](../COMMON-STANDARD.md#54-component-patterns-shadcnui-based)), plus:

| Key | Where | Action |
|---|---|---|
| F9 | Kasir | Open payment (cart not empty) |
| `n*` | Scan fields | Quantity for the next add (IS-10); Esc clears it |
| ↑ / ↓, Enter | Search results | Move and add (IS-14) |

### 9.7 Sound

Generated with the Web Audio API (no audio files): success = one short high tone, error = two low tones, warning = one mid tone. Per-device toggle "Bunyi saat scan" (default on). Sounds never replace visible feedback.

### 9.8 Printing

The mechanism and paper sizes are [COMMON-STANDARD §9](../COMMON-STANDARD.md#9-printing-and-documents). Kasir specifics:

- **PR-01 Print views:** receipt, return receipt, shift recap, test receipt and product labels (P2). Width 58 mm (about 32 characters) or 80 mm (about 48 characters) from the device setting, sent as `?width=58|80` to every print view; the server renders 58 mm for any other value (KASIR-DEF-002); black only, Inter at weight ≥ 500, 11–12 px, tabular figures, no gray.
- **PR-02 Content** per BR-27; reprints carry **SALINAN** under the header, decided by the server (one original per sale; a voided sale prints **DIBATALKAN**, KASIR-DEF-003); return receipts show "RETUR" and the original number; receipts end with the receipt code (P2): the sale number without dashes as Code 128 with module width 0.25 mm (two dots at 203 dpi), bar height ≥ 8 mm and quiet zones ≥ 10 modules, so it fits 58 mm paper; the number with dashes is printed underneath. Lookups accept the number with or without dashes (IS-11, SALES-LOOKUP), and HW-03 proves it scans back. Logos are off by default (D-10; thermal logos print poorly).
- **PR-03 Printing** loads the view in a hidden iframe and calls `print()`; `afterprint` returns focus to the scan field. If the iframe cannot print, **Buka struk** opens the view in a new tab.
- **PR-04 Auto-print** after a completed sale when the device setting is on; otherwise the result panel shows **Cetak struk**.
- **PR-05 Browser setup:** margins none, scale 100%, headers and footers off, the thermal printer as default. Silent printing is not promised; optional Chrome kiosk printing is described in HW-05 ([06](06-TEST-SECURITY.md)).
- **PR-06 Failure:** browsers cannot report paper or connection errors, so the result panel always offers **Cetak ulang**.
- **PR-07 Product labels (CAP-16, P2).** **Cetak label** on the product form opens a dialog:
  - Jumlah 1–200 (default 1);
  - Ukuran 58 mm, 80 mm or A4 (default from the device paper width);
  - Kode: the product code by default, or one of the product's barcodes.

  The print view `products.labels` shows, per label, the product name (two lines at most) and the code as Code 128 (EAN-13/UPC-A for such barcodes) with its text underneath, sized per IS-21. Thermal rolls print one label per row; A4 prints a 3 × 8 grid of 70 × 37 mm labels, which fits common 24-label sheets and plain paper. A code too long for the chosen size at the IS-21 minimum is refused with "Kode terlalu panjang untuk label ini." Labels carry no price, so a price change never leaves stale labels: the scan shows the current price.

58 mm receipt (synthetic):
```text
          NAMA OUTLET
   Alamat outlet, Yogyakarta
       Telp. 0274-000000
--------------------------------
No    LTS1-261205-0007
Tgl   05-12-2026 14:32 WIB
Kasir Rina
--------------------------------
Pulpen gel hitam
  3 x 4.500               13.500
Spidol permanen hitam
  1 x 9.500                9.500
--------------------------------
Subtotal                  23.000
Diskon                    -1.500
TOTAL                     21.500
Tunai                     50.000
Kembalian                 28.500
--------------------------------
  Terima kasih atas kunjungan
             Anda
   || ||| | |||| || ||| | ||
       LTS1-261205-0007
```

### 9.9 Catalog freshness and quick cash

- **Catalog:** Kasir and stock-entry screens load the outlet's active catalog once (`catalog.index`: id, name, code, barcodes, packs, price, unit, sellable, stock quantity, category, photo hash) with a version stamp. It refreshes in the background when the tab regains focus after more than 2 minutes, after each completed sale if the response reports a newer version, and on a scan miss (IS-07). Above ~5,000 products the screens switch to server search (A-4).
- **Quick-cash chips** for an amount due *D*: "Uang pas", then for m ∈ {5.000, 10.000, 20.000, 50.000, 100.000} the smallest multiple of m strictly greater than *D*, distinct, ascending, at most four. Examples: 125.000 → 130.000, 140.000, 150.000, 200.000; 26.500 → 30.000, 40.000, 50.000, 100.000; 3.000 → 5.000, 10.000, 20.000, 50.000.
- **Denominations** in the shift count: 100.000, 50.000, 20.000, 10.000, 5.000, 2.000, 1.000, 500, 200, 100, plus "Lainnya (Rp)"; the total fills the counted amount.

### 9.10 Product import and label details (P2)

Decisions where the contract leaves a detail open (VS13); the contract and BR rules still win.

- **Import columns (IMP-TEMPLATE, IMP-PREVIEW).** Header row, first sheet, in the template order: *Nama produk* (required), *Kode produk* (empty = generated `P000123`), *Barcode* (several separated by `|`), *Kategori* (created when missing, matched case-insensitively; an inactive one is refused), *Satuan* (code or name, empty = pcs), *Harga jual* (required column; a cell may stay empty = 0 = not sellable; needs `products.price`), *Stok minimum*, *Stok awal* and *Harga beli* (per unit; required with Stok awal while costing is on, BR-17). A header is matched after lowercasing and dropping everything but letters and digits, with a few synonyms (*SKU*, *Nama*, *Harga*, *Stok*); unknown columns are ignored and named in the preview. Quantities are plain digits with a decimal comma or dot; `1.000` or `1,000` is refused as ambiguous (one or a thousand) rather than guessed.
- **Preview and commit.** The preview reads the file and keeps nothing but its rows in the cache for 30 minutes, and only when no row has an error; the token it returns is also the idempotency key of the commit. The table shows rows with errors first, at most 200 rows. The commit checks every row again inside its transaction, then writes categories, products, barcodes and one TB document *Stok awal (impor)* (source `import`, one line per product with stock) through the receiving service, bumps the catalog version once and writes one `import.completed` audit entry (counts and the TB number, no product data). There is no per-product `product.created` entry: that entry and `created_by` are the trail.
- **Labels (PR-07).** Modules are 0.375 mm (three dots at 203 dpi, above the IS-21 minimum of 0.33 mm) and fall back to 0.33 mm only when the code needs it; bars are 12 mm; quiet zones are 10 modules. The usable width is 48 mm on a 58 mm roll, 72 mm on an 80 mm roll and 66 mm in a 70 mm A4 cell; a code that does not fit at 0.33 mm is refused with *Kode terlalu panjang untuk label ini.* A valid EAN-13, or a valid 12 digit UPC-A (the same bars as EAN-13 with a leading zero), is printed as EAN-13; every other code is Code 128 (sets B and C, the shortest symbol sequence). A product code with characters outside printable ASCII cannot be printed (*Kode ini tidak bisa dibuat menjadi barcode.*). On rolls each label is its own page.
- **Receipt code (PR-02).** Only the sale receipt, original and SALINAN, carries it, below the footer; the return receipt keeps showing the original number as text.

## 10. Visual design system

The palette (Latansa Warm Bronze, light theme only), tokens, typography, spacing, shape, elevation, icons and motion are [COMMON-STANDARD §6–§7](../COMMON-STANDARD.md#6-visual-design-system); `resources/css/tokens.css` (shared) and `resources/css/brand.css` (Kasir's brand column) implement them. This section holds Kasir's uses only.

### 10.1 Identity
- **Product identity** ([COMMON-STANDARD §6.2](../COMMON-STANDARD.md#62-product-identities-and-palettes)): Latansa Warm Bronze, warm and tactile like paper and leather stationery. The browser tab title is `{Halaman} · Kasir Latansa` (for example `Beranda · Kasir Latansa`); the sign-in image side is a warm photograph of stationery on a desk; the start pages and navigation are composed per role (§5.1, W-12, W-12A). Kasir Latansa and Latansa Jogja are told apart by name, tab title, favicon, sign-in image and dashboard content, never by colour alone.
- **Logo (D-10, decided 2026-12-05):** the original logo is a private production asset. The owner provisions it on the files volume and the app serves it through `brand.logo`; it is never in the repository, its history, CI artifacts or the image. The horizontal colour logo appears on the sign-in page (height 40 px) and in the sidebar header (28 px), and the mark in the collapsed sidebar, never distorted or recoloured. Until it is provisioned, or when the file is missing, the app shows the wordmark "Kasir Latansa" in `--foreground`, semibold. The favicon and app icon stay the white letter mark **K** on the primary (COMMON-STANDARD §6.4).
- The private DesainPakeAI prototype and the interactive preview already show the logo files as COMMON-STANDARD §6.4 allows (the lockup on the sign-in form and in the expanded sidebar, the cropped symbol in the rail); the public repository never holds them.
- Receipts and labels stay text-only: they carry the outlet's identity (BR-27), never the logo by default.

### 10.2 Kasir uses of the tokens

| Element | Treatment |
|---|---|
| POS total, change, cash difference | `figure-xl`, tabular figures, always with a text label (UXD-17) |
| Payment total, Beranda figures | `figure` |
| Cash difference | "Pas" success, "Lebih" warning, "Kurang" destructive; each with its word |
| Stock state | "Menipis" warning tint, "Habis" and "Minus" destructive tint; each with its word |
| Shift chip | "Shift buka" success tint, "Belum buka shift" neutral, "Menunggu tutup" warning tint |
| Unknown-code banner and chip, offline banner | Warning tint with an icon and text |
| Scanned or changed line | `--highlight` with the 2 px primary left bar, fading over `--dur-highlight`; static outline under reduced motion |
| Void, cancel, deactivate | Destructive; filled only inside the confirmation |
| Icon-only buttons (×, −, +) | Accessible names such as "Hapus Spidol permanen hitam" |

### 10.3 Motion at the counter
- Scan feedback, cart lines, totals and focus moves are instant (`--dur-instant`); only the highlight fades.
- The payment dialog, result panel and toasts follow COMMON-STANDARD §7; nothing delays the next scan.
- Steppers, keypads and scan-screen controls have no press scale.

### 10.4 Formats
Formats follow COMMON-STANDARD §5.5. Kasir adds:
- negatives `-Rp 5.000` or the word "Kurang";
- input accepts comma or dot as the decimal separator (BR-02);
- date and time on receipts and in dense tables `08-09-2026 14:35 WIB` (COMMON-STANDARD §5.5);
- all times in WIB (BR-23);
- examples: receipts `05-12-2026 14:32 WIB`; Beranda and detail pages `05 Desember 2026` and `05 Desember 2026, 14:32 WIB`; activity history and the audit log `05 Desember 2026, 14:32:07 WIB`; dense tables and typed dates `05-12-2026`.

## 11. Writing guide and glossary

Voice, list states and formats follow [COMMON-STANDARD §5.4–§5.5](../COMMON-STANDARD.md#55-writing-and-formats). Kasir adds:

- **Address:** "Anda" only when needed; no blame.
- **Capitalization:** sentence case for titles, labels and buttons ("Tutup shift", not "Tutup Shift").
- **Buttons** name the object when the consequence matters ("Simpan penerimaan", "Batalkan transaksi"). Dismiss buttons say **Kembali**: never "Ya/Tidak", and never "Batal" in a dialog whose action is "Batalkan…".
- **Errors** name the item and the way out: "Stok Spidol permanen hitam tidak cukup. Tersedia 3 pcs."
- **Helper text** appears only when a format or consequence is unclear; placeholders show a format and never replace labels.
- **Messages are complete sentences** with variables, never assembled from fragments; plural-neutral wording ("{n} produk").

| Concept | UI term | Concept | UI term |
|---|---|---|---|
| Sale | Transaksi / penjualan | Receipt | Struk |
| Cash / change | Tunai / kembalian | Opening float | Modal awal |
| Cash in / out | Kas masuk / kas keluar | Shift close | Tutup shift |
| Void | Batalkan transaksi (status "Dibatalkan") | Return / refund | Retur / pengembalian uang |
| Receiving | Terima barang (penerimaan) | Issue | Keluarkan barang (pengeluaran) |
| Stock count | Hitung stok | Adjustment | Penyesuaian |
| Approval / approver | Persetujuan / penyetuju | Product code | Kode produk |
| Unit / pack | Satuan / kemasan | Supplier / delivery note | Pemasok / surat jalan |
| Cost / selling price | Harga beli (HPP) / harga jual | Roles | Owner, Admin Operasional, Kasir (never translated) |
| Low / negative stock | Stok menipis / stok minus | Draft | Draf |

## 12. Accessibility checklist

A11Y-01…A11Y-12 are [COMMON-STANDARD §5.6](../COMMON-STANDARD.md#56-accessibility-a11y); axe and the layout checks run in E2E-UI-01. Kasir specifics:

- **A11Y-04:** sign-in fields use `autocomplete` `username`, `current-password`, `new-password` and `one-time-code`.
- **A11Y-06:** the scan live-region text is in §9.1.
- **A11Y-08:** money states carry words: "Kurang", "Lebih", "Pas".
- **A11Y-12:** Kasir's keyboard paths are in §9.6.

## 13. UX acceptance targets

Validated with the UX checklist and tests in [06](06-TEST-SECURITY.md).

| ID | Target |
|---|---|
| UXT-01 | Scan → line updated with sound in ≤ 100 ms on the counter device (preloaded catalog) |
| UXT-02 | Cart → completed cash sale in ≤ 3 deliberate actions; non-cash in ≤ 3 |
| UXT-03 | Checkout response p95 ≤ 1 s at go-live volume on the production server |
| UXT-04 | A first-time cashier, after a 5-minute briefing, opens a shift and completes a 3-item cash sale with receipt in ≤ 3 minutes without help |
| UXT-05 | Closing a shift takes ≤ 2 minutes excluding physical cash counting |
| UXT-06 | Admin Operasional receives a 10-line delivery with a scanner in ≤ 3 minutes |
| UXT-07 | Every visible action works or shows why it is unavailable (no dead buttons, no placeholders) |
| UXT-08 | No duplicate sale or document under network-failure and double-click tests; no draft lost on reload |
| UXT-09 | Kasir, Terima and Hitung are fully usable at 360 px wide and by keyboard alone |
| UXT-10 | Owner reaches today's net sales and cash differences in ≤ 1 action after opening the app |
| UXT-11 | Admin Operasional reaches each of the day's work queues in ≤ 1 action after opening the app |

## 14. Interactive preview, DesainPakeAI reference and briefs

**Review artifact:** the owner reviews Kasir's visual direction in the interactive preview `KASIR-LATANSA-INTERACTIVE-PREVIEW.html` ([COMMON-STANDARD §13.3](../COMMON-STANDARD.md#133-interactive-previews)): one private file opened by double-click, on synthetic data, with the Warm Bronze identity and the preview strip's role switcher. It shows Masuk; the Owner's executive Beranda (W-12) and the Admin Operasional's operational Beranda (W-12A); Kasir with photos, a simulated scan, the cart, payment and the result; Transaksi; Stok; Produk and Ubah produk with the photo controls; Laporan; Pengaturan for the Owner; Pencarian Cepat; and the shell at phone, tablet and desktop widths, with the motion of COMMON-STANDARD §7. It is sent to the owner and never committed, because it shows the private logo. **The owner's visual approval of the preview gates coding** ([08 §2](08-EXECUTION.md#2-blockers-and-owner-inputs)). Where the approved preview and a wireframe differ, the preview wins on visual treatment and the contracts win on behaviour.

**DesainPakeAI reference:** the earlier prototype in Kasir's own DesainPakeAI project (react-jsx pages, synthetic data, free-license sample photos) stays a reference only (COMMON-STANDARD §13.2). It predates the final roles and the Warm Bronze palette, so it still shows Corporate Navy, and it is not revised to match the preview. The owner receives its link privately; the link and project details are not stored in this repository. Every control in it carries the `data-action` ID of its action in [actions.json](../contracts/actions.json), as the app will (E2E-UI-01).

| Page | Frame | Wireframe | What it shows |
|---|---|---|---|
| `masuk` | desktop 1280 × 800 | W-16 | Split sign-in: the form with the logo lockup on white, a stationery photo without text; `?state=salah` shows the wrong-password message |
| `masuk-hp` | phone 390 × 844 | W-16 | Form-first sign-in without imagery |
| `beranda` | desktop 1440 × 900 | W-12 | Owner dashboard: period presets, KPI strip with comparisons, trend chart with tooltip and table, attention list, payment or category mix, best sellers with thumbnails, open shifts, latest sales; outlet scope from the switcher |
| `beranda-hp` | phone 390 × 844 | W-12 | The same dashboard, KPIs and attention first |
| `beranda-memuat` | desktop 1440 × 900 | W-12 | Loading skeleton |
| `beranda-kosong` | phone 390 × 844 | W-12 | No sales yet today, with **Lihat 7 hari terakhir** |
| `pencarian-cepat` | desktop 1280 × 800 | §5.3 | Pencarian Cepat open over Beranda with the query "hvs": groups, highlight, keyboard selection and records after a simulated debounce |
| `kasir` | desktop 1440 × 900 | W-02 | Catalog grid with stationery photos and placeholders, category chips, scan field, stock states, cart column with steppers, total and **Bayar** |
| `kasir-bayar` | desktop 1440 × 900 | W-03 | Cash payment with quick amounts and change |
| `kasir-selesai` | desktop 1440 × 900 | W-04 | Completed sale with change, print state and the next sale |
| `kasir-hp` | phone 390 × 844 | W-01 | Two-column grid, chips, sticky cart bar and the cart bottom sheet |
| `kasir-hp-bayar` | phone 390 × 844 | W-03 | QRIS payment as a bottom sheet |
| `produk` | desktop 1440 × 900 | SCR-PRODUCTS | No. column, 32 px thumbnails, search, category and status filters (with Belum ada harga), sort headers, **Muat lebih banyak**; a two-line list below 768 px |
| `produk-ubah` | phone 390 × 844 | W-14 | Photo field: **Ambil foto** on touch devices, **Pilih foto** / **Ganti foto**, the new photo marked "Baru" with **Batalkan foto baru**, **Hapus foto** with **Urungkan hapus**, the §3.7 helper text; fields, several barcodes and the duplicate-barcode error |
| `stok-hp` | phone 390 × 844 | W-09 | Stock list per outlet with No., thumbnails, Menipis / Minus / Habis filters, receive, issue and count actions |

Every prototype page is responsive and can be checked at 390, 768, 1024 and 1440 px. Each page shows one role; links to screens without a prototype page have their production target in the contract but no designed page; search results, payments and saves are simulated with synthetic data.

Screens the preview does not show follow their wireframes and reuse the components the preview shows. The briefs below stay as the brief for any later DesainPakeAI pass, which must not delay VS slices. No paid usage without owner approval; logo files are not uploaded to external services until D-10 approves.

**Shared inputs for every brief:**
- the referenced wireframe;
- tokens and motion from COMMON-STANDARD §6–§7 and Kasir's uses in §10;
- copy and glossary (§11) and synthetic data from the wireframes;
- shadcn/ui (new-york style), Lucide and Inter only; Indonesian UI; light theme only.

**Viewports, phone first:** 360×800 (phone), then 768×1024 (tablet) and 1280×800 (desktop).

**States:** default, loading, empty, error, disabled-with-reason, success.

**Shared acceptance:**
- structure matches the wireframe;
- one filled primary action per view;
- contrast per COMMON-STANDARD §6.3;
- COMMON-STANDARD §5.6 checks;
- motion per COMMON-STANDARD §7, including reduced motion.

**Expected exports:**
- one PNG per viewport and state;
- an annotated component list mapped to shadcn/ui;
- token deltas, if any, proposed as a COMMON-STANDARD change for owner approval.

Exports are stored only after review, under `docs/design/` with synthetic data.

| ID | Screen(s) | Design intent | Specific content and states | Specific acceptance |
|---|---|---|---|---|
| DP-01 | Kasir (W-01, W-02, W-05) | Calm, fast counter screen; cart and total readable at arm's length | 0, 2, 15 lines; catalog grid with photos, placeholders and stock states; category chips; cart sheet on phones; unknown-code banner and chip; stock-blocked line; offline banner; open-shift card; stale-shift warning | Total and **Bayar** visible without scrolling at all viewports; scan field never hidden by the keyboard |
| DP-02 | Pembayaran + Transaksi selesai (W-03, W-04) | Certainty about money | Cash with chips, insufficient cash, split QRIS + cash, in-flight, unknown outcome, price changed, success with change | Change and shortfall unmistakable without color; commit button state obvious |
| DP-03 | Shift open/close (W-05, W-06) | Honest, blame-free reconciliation | Blind count, denominations, Pas/Lebih/Kurang, recount, recap | Expected cash never visible before the count is submitted |
| DP-04 | Perlu persetujuan (W-07) | Quick handover to an approver | Approver list, locked approver, wrong PIN, success | Completes with two actions; PIN field numeric |
| DP-05 | Stok hub + Terima barang (W-09, W-10) | One-handed phone use in a storeroom | Pack line, unknown barcode, draft restored, save in flight, result | Sticky save bar never hides the last line |
| DP-06 | Hitung stok (W-11) | Accurate counting without bias | Counting, uncounted list, review with differences, posted | System quantity hidden until review |
| DP-07 | Beranda (W-12, W-12A) | The Owner's overview and exceptions in one glance; the Admin Operasional's work queues and next actions | Executive: period presets, outlet scope, KPI strip with comparisons, loading, no sales yet, attention items, trend chart with tooltip and table, payment or category mix, best sellers with thumbnails, open shifts, latest sales, setup checklist, costing on/off. Operational: queues with counts, all queues empty, quick actions, open shifts, latest stock documents | Every figure and queue count reconciles with its list or report (FT-RPT-02) and opens it |
| DP-08 | Laporan (W-13) | Trustworthy numbers that match exports | Each tab, empty period, long tables on phone, costing hidden/visible | Totals row and definitions (BR-30) reachable |
| DP-09 | Produk form + Daftarkan barcode (W-08, W-14) | Fast catalog entry with a scanner | Photo field (new, saved, removed, wrong type, too large), multiple barcodes, duplicate barcode error, pack section, price optional from Terima and Hitung | Enter in the barcode field never submits |
| DP-10 | Masuk + Buat kata sandi baru (W-16) | Simple, trustworthy entry | Split layout from 1024 px with the logo lockup and a restrained stationery photo; wrong password, throttled, forced change, 2FA challenge | Works with password managers; the logo only in the private prototype and preview until D-10 (COMMON-STANDARD §6.4) |
| DP-11 | Struk 58/80 mm (§9.8) | Legible thermal output | Sale, copy (SALINAN), return, shift recap | 32/48 characters per line, black only |
| DP-12 | Kerangka aplikasi (SCR-SHELL, §5) | Navigation a first-time user understands on any device | Canvas frame and inset panel, sidebar groups expanded and as the icon rail with flyouts, drawer, phone bottom navigation per role, shift chip states, outlet switcher, offline banner | Every destination of the role reachable in two actions or fewer; bottom navigation hidden on task screens |
| DP-13 | Pencarian Cepat (SCR-CMDK, §5.3) | Reach any page or record from anywhere | Suggestions before typing, grouped results with highlight, records loading, no result, the phone sheet, the Kasir role | Keyboard-only use; never opens from a focused scan field; nothing commits from the palette |
