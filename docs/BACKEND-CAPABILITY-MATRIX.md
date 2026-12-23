# Backend capability matrix

This document maps every screen action in `contracts/actions.json` to the backend routes, client handlers, roles and tests that implement it. It is the checklist for a front-end rebuild: every action here must keep working, with the same permission, route and error behavior.

**Generated file. Do not edit by hand.** Regenerate with `node scripts/capability-matrix.mjs`; verify it is current with `node scripts/capability-matrix.mjs --check` (exits 1 when this file or `contracts/backend-map.json` is stale). The machine-readable twin is `contracts/backend-map.json`.

## Summary

| Item | Count |
|---|---|
| Screens | 46 |
| Actions in the contract | 278 |
| Actions rendered in the front end | 276 |
| Actions cut (DIPOTONG, `contracts/cuts.json`) | 2 |
| Actions missing in the front end | 0 |
| Routes in the contract | 123 |
| Routes registered (FT-CONTRACT-01 compares them with `route:list`) | 122 (111 non-system) |
| Routes cut (DIPOTONG) | 1 |
| Actions without tests | 0 |
| Test IDs not found in test sources | 0 |
| Manual device checks (docs/06, G-11) | 4 |
| Routes without action | 0 |
| Unknown targets | 0 |

## Roles legend

| Role | Name | Note |
|---|---|---|
| `owner` | Owner | All permissions |
| `admin` | Admin Operasional | 20 permissions |
| `cashier` | Kasir | 3 permissions |
| `guest` | guest | Signed-out visitor |
| `auth` | Any signed-in role | Any active signed-in user |
| `public` | public | No session required (health and version endpoints) |

Roles are computed from `contracts/permissions.json` with feature flags at their defaults (`KASIR_DISCOUNT=on`, `KASIR_COSTING=on`); with `KASIR_DISCOUNT=off` nobody holds `pos.discount`, with `KASIR_COSTING=off` nobody holds `reports.costing`. Permission syntax: `a|b` any of, `a+b` all of, `approval:<key>` the role may request that approval (it can then proceed once an approver confirms), `auth`, `guest`, `public`. Outlet scope (rule R1) and own-record limits (R-VIEW) apply on top and are not shown here.

## SCR-SHELL

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `SHELL-SKIP` | Lewati ke konten | link | `auth` | `owner`, `admin`, `cashier` | `client:focus-main` | client | `E2E-ROLE-01` | yes |
| `SHELL-NAV-HOME` | Beranda | nav | `reports.view` | `owner`, `admin` | `dashboard` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-POS` | Kasir | nav | `pos.sell` | `owner`, `admin`, `cashier` | `pos.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-SALES` | Transaksi | nav | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-STOCK` | Stok | nav | `stock.view` | `owner`, `admin` | `stock.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-PRODUCTS` | Produk | nav | `products.view` | `owner`, `admin` | `products.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-REPORTS` | Laporan | nav | `reports.view` | `owner`, `admin` | `reports.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-NAV-ADMIN` | Pengaturan | nav | `settings.manage\|users.manage\|audit.view` | `owner` | `admin.index` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `SHELL-SIDEBAR` | Ciutkan menu / Lebarkan menu | toggle | `auth` | `owner`, `admin`, `cashier` | `client:sidebar` | client (sidebar state cookie) | `E2E-ROLE-01` | yes |
| `SHELL-MENU-SHEET` | Menu | button | `auth` | `owner`, `admin`, `cashier` | `client:nav-sheet` | client | `E2E-ROLE-01` | yes |
| `SHELL-NAV-SUB` | Sub-menu Transaksi / Stok / Produk / Laporan / Pengaturan (docs/04 section 5.1) | nav | `pos.sell\|sales.view_all\|shift.own\|shift.manage\|stock.view\|stock.receive\|stock.issue\|stock.count\|products.view\|categories.manage\|products.import\|reports.view\|settings.manage\|users.manage\|audit.view` | `owner`, `admin`, `cashier` | `admin.audit.index`, `admin.outlet.edit`, `admin.payment-methods.index`, `admin.units.index`, `admin.users.index`, `categories.index`, `products.import.create`, `products.index`, `reports.index`, `sales.index`, `shifts.index`, `stock.counts.index`, `stock.documents.index`, `stock.index`, `stock.issue.create`, `stock.receive.create` | GET | `E2E-ROLE-01`, `E2E-UI-01`, `FT-ACL-01` | yes |
| `SHELL-BOTTOM-NAV` | Navigasi bawah (tujuan per peran, docs/04 section 5.1) + Menu | nav | `reports.view\|pos.sell\|sales.view_all\|stock.view\|stock.receive\|stock.count\|products.view\|settings.manage\|users.manage\|audit.view` | `owner`, `admin`, `cashier` | `admin.index`, `dashboard`, `pos.index`, `products.index`, `reports.index`, `sales.index`, `stock.counts.index`, `stock.index`, `stock.receive.create`, `client:nav-sheet` | GET; Menu opens the navigation drawer | `E2E-ROLE-01`, `E2E-UI-01` | yes |
| `SHELL-OUTLET-SWITCH` | Ganti outlet | menu | `auth` | `owner`, `admin`, `cashier` | `outlet.switch` | session outlet changes; drafts are per outlet | `FT-ACL-02` | **DIPOTONG** |
| `SHELL-SHIFT-MENU` | Shift buka / Belum buka shift / Menunggu tutup | menu | `pos.sell` | `owner`, `admin`, `cashier` | `client:shift-menu` | client | `E2E-SHIFT-01` | yes |
| `SHELL-SHIFT-SUMMARY` | Ringkasan shift | link | `shift.own` | `owner`, `admin`, `cashier` | `shifts.show` | GET | `E2E-SHIFT-01` | yes |
| `SHELL-CASH-IN` | Kas masuk | dialog | `shift.own` | `owner`, `admin`, `cashier` | `client:open SCR-CASHMOVE` | client | `E2E-SHIFT-01` | yes |
| `SHELL-CASH-OUT` | Kas keluar | dialog | `shift.own` | `owner`, `admin`, `cashier` | `client:open SCR-CASHMOVE` | client | `E2E-SHIFT-01` | yes |
| `SHELL-SHIFT-CLOSE` | Tutup shift | link | `shift.own` | `owner`, `admin`, `cashier` | `shifts.close.edit` | GET | `E2E-SHIFT-01` | yes |
| `SHELL-ACCOUNT-MENU` | Akun | menu | `auth` | `owner`, `admin`, `cashier` | `client:account-menu` | client | `E2E-ROLE-01` | yes |
| `SHELL-PROFILE` | Akun saya | link | `auth` | `owner`, `admin`, `cashier` | `profile.edit` | GET | `E2E-ROLE-01` | yes |
| `SHELL-PIN` | PIN persetujuan | link | `approvals.give` | `owner`, `admin` | `pin.edit` | GET | `E2E-ROLE-01`, `FT-APPR-01` | yes |
| `SHELL-DEVICE` | Perangkat ini | link | `auth` | `owner`, `admin`, `cashier` | `device.test` | GET | `E2E-DEVICE-01` | yes |
| `SHELL-LOGOUT` | Keluar | button | `auth` | `owner`, `admin`, `cashier` | `logout` | session ends, audit auth.logout; device drafts stay per user | `E2E-AUTH-01`, `FT-AUTH-01` | yes |
| `SHELL-HID-SCAN` | Scanner (HID) | device | `auth` | `owner`, `admin`, `cashier` | `client:scan-router` | bursts routed to the screen's scan handler or blocked in dialogs | `E2E-POS-02`, `HW-01`, `HW-02` | yes |
| `SHELL-KEY-F2` | F2 | shortcut | `auth` | `owner`, `admin`, `cashier` | `client:focus-scan` | client | `E2E-POS-02` | yes |
| `SHELL-KEY-ESC` | Esc | shortcut | `auth` | `owner`, `admin`, `cashier` | `client:dismiss` | client | `E2E-POS-02` | yes |
| `SHELL-KEY-CTRL-ENTER` | Ctrl+Enter | shortcut | `auth` | `owner`, `admin`, `cashier` | `client:commit-primary` | runs the commit | `E2E-POS-02` | yes |
| `CMDK-OPEN` | Cari… (Ctrl K, ⌘K) / tombol cari | shortcut | `auth` | `owner`, `admin`, `cashier` | `client:command-palette` | client: opens SCR-CMDK | `E2E-CMDK-01` | yes |

## SCR-CMDK

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `CMDK-QUERY` | Cari halaman, tindakan, produk, atau nomor transaksi | form | `auth` | `owner`, `admin`, `cashier` | `search` | Navigasi and Tindakan filter on the client from the user's permissions; records GET search after a 250 ms debounce | `E2E-CMDK-01`, `FT-SEARCH-01` | yes |
| `CMDK-NAV` | Navigasi: halaman | nav | `auth` | `owner`, `admin`, `cashier` | `admin.audit.index`, `admin.outlet.edit`, `admin.payment-methods.index`, `admin.units.index`, `admin.users.index`, `categories.index`, `dashboard`, `device.test`, `pos.index`, `products.index`, `profile.edit`, `reports.index`, `sales.index`, `shifts.index`, `stock.counts.index`, `stock.documents.index`, `stock.index`, `stock.issue.create`, `stock.receive.create` | GET | `E2E-CMDK-01`, `FT-ACL-01` | yes |
| `CMDK-ACTION` | Tindakan: Tambah produk / Terima barang baru / Mulai hitung stok / Tambah pengguna / Cetak ulang struk | nav | `products.manage\|stock.receive\|stock.count\|users.manage\|sales.reprint` | `owner`, `admin`, `cashier` | `admin.users.create`, `products.create`, `sales.index`, `stock.counts.index`, `stock.receive.create` | GET: opens a page or form only; never commits, voids, refunds or moves money | `E2E-CMDK-01` | yes |
| `CMDK-RECORD` | Hasil: produk, penjualan, retur, dokumen stok | link | `products.view\|pos.sell\|sales.view_all\|stock.view` | `owner`, `admin`, `cashier` | `products.edit`, `sales.show`, `stock.documents.show`, `stock.items.show` | GET: a product opens Ubah produk with products.manage, otherwise its stock card; a sale or a return (RT) opens the sale; a TB, BK or SO number opens the document | `E2E-CMDK-01`, `FT-SEARCH-01` | yes |
| `CMDK-MORE` | Lihat semua di Produk | link | `products.view` | `owner`, `admin` | `products.index` | GET with q | `E2E-CMDK-01` | yes |
| `CMDK-CLOSE` | Tutup (Esc) | button | `auth` | `owner`, `admin`, `cashier` | `client:dismiss` | client | `E2E-CMDK-01` | yes |

## SCR-LOGIN

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `LOGIN-SUBMIT` | Masuk | form | `guest` | `guest` | `login.store` | session started; audit auth.login or auth.failed | `E2E-AUTH-01`, `FT-AUTH-01` | yes |

## SCR-2FA-CHALLENGE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `TFA-SUBMIT` | Verifikasi | form | `guest` | `guest` | `two-factor.login.store` | session started; audit | `FT-AUTH-03` | yes |

## SCR-PWD-REQUIRED

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PWD-REQ-SUBMIT` | Simpan kata sandi | form | `auth` | `owner`, `admin`, `cashier` | `password.required.update` | password hash updated; must_change_password=false; other sessions end; audit | `E2E-AUTH-01`, `FT-AUTH-02` | yes |
| `PWD-REQ-LOGOUT` | Keluar | button | `auth` | `owner`, `admin`, `cashier` | `logout` | session ends | `FT-AUTH-02` | yes |

## SCR-HOME

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `HOME-NET-SALES` | Penjualan bersih | link | `reports.view` | `owner`, `admin` | `reports.index` | GET tab=summary with the dashboard period and outlet scope | `E2E-RPT-01`, `FT-RPT-01` | yes |
| `HOME-PAYMENTS` | Rincian per metode / Rincian per produk | link | `reports.view` | `owner`, `admin` | `reports.index` | GET tab=payments (Metode bayar) or tab=products (Kategori) with the period and scope | `E2E-RPT-01` | yes |
| `HOME-PERIOD` | Hari ini / 7 hari / 30 hari | filter | `reports.view` | `owner`, `admin` | `dashboard` | GET with period; comparison baseline per docs/03 section 9 | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-KPI-COUNT` | Transaksi | link | `sales.view_all` | `owner`, `admin` | `sales.index` | GET with the period and scope | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-KPI-AVG` | Rata-rata per transaksi | link | `reports.view` | `owner`, `admin` | `reports.index` | GET tab=summary with the period and scope | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-KPI-CASH` | Selisih kas | link | `shift.manage` | `owner`, `admin` | `shifts.index` | GET with the period (closed shifts) | `E2E-SHIFT-01`, `FT-RPT-02` | yes |
| `HOME-MIX` | Metode bayar / Kategori | toggle | `reports.view` | `owner`, `admin` | `client:mix-tab` | client: switches the breakdown | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-ATTN-CASH` | Selisih kas di {n} shift | link | `shift.manage` | `owner`, `admin` | `shifts.index`, `shifts.show` | GET: one shift opens it, several open Shift for the period | `E2E-RPT-01` | yes |
| `HOME-ATTN-VOIDS` | {n} transaksi dibatalkan | link | `reports.view` | `owner`, `admin` | `reports.index` | GET tab=returns with the period and scope | `E2E-RPT-01` | yes |
| `HOME-ATTN-LOW` | {outlet}: {n} produk stok menipis | link | `stock.view` | `owner`, `admin` | `stock.index` | GET filter=low with that outlet | `E2E-RPT-01` | yes |
| `HOME-ATTN-NEG` | {outlet}: {n} produk stok minus | link | `stock.view` | `owner`, `admin` | `stock.index` | GET filter=negative with that outlet | `E2E-RPT-01` | yes |
| `HOME-ATTN-UNPRICED` | {n} produk belum ada harga jual | link | `products.view` | `owner`, `admin` | `products.index` | GET filter=unpriced | `E2E-RPT-01`, `FT-PROD-02` | yes |
| `HOME-ATTN-COUNT` | Hitung stok menunggu posting | link | `stock.count` | `owner`, `admin` | `stock.counts.show` | GET | `E2E-INV-02` | yes |
| `HOME-ATTN-NOPIN` | {n} penyetuju belum membuat PIN | link | `users.manage` | `owner` | `admin.users.index` | GET with nopin=1 | `E2E-ADMIN-01` | yes |
| `HOME-ATTN-BACKUP` | {n} peringatan backup | link | `backup.manage` | `owner` | `admin.backup.index` | GET | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-ATTN-COST` | {n} produk HPP belum lengkap | link | `reports.costing` | `owner` | `reports.index` | GET tab=profit | `FT-RPT-01` | yes |
| `HOME-OPEN-SHIFT` | Shift berjalan: {outlet} · Shift {nama} · {kasir} sejak {jam}, kas seharusnya | link | `shift.manage` | `owner`, `admin` | `shifts.show` | GET | `E2E-SHIFT-01` | yes |
| `HOME-SHIFT-MORE` | Shift | link | `shift.manage` | `owner`, `admin` | `shifts.index` | GET | `E2E-SHIFT-01` | yes |
| `HOME-TOP-PRODUCT` | Produk terlaris: baris produk | link | `products.manage` | `owner`, `admin` | `products.edit` | GET | `E2E-RPT-01` | yes |
| `HOME-TOP-MORE` | Laporan | link | `reports.view` | `owner`, `admin` | `reports.index` | GET tab=products with the period and scope | `E2E-RPT-01`, `FT-RPT-02` | yes |
| `HOME-RECENT-OPEN` | Transaksi terakhir: nomor | link | `sales.view_all` | `owner`, `admin` | `sales.show` | GET | `E2E-RPT-01` | yes |
| `HOME-RECENT-MORE` | Penjualan | link | `sales.view_all` | `owner`, `admin` | `sales.index` | GET with today and the scope | `E2E-RPT-01` | yes |
| `HOME-SETUP` | Persiapan outlet: Outlet & struk / Pengguna / Produk / Stok awal / Tes scanner & printer | link | `settings.manage\|users.manage\|products.manage` | `owner`, `admin` | `admin.outlet.edit`, `admin.users.index`, `device.test`, `products.create`, `products.import.create`, `stock.receive.create` | GET | `E2E-ADMIN-01` | yes |
| `HOME-OPS-NOPHOTO` | {n} produk belum ada foto | link | `products.manage` | `owner`, `admin` | `products.index` | GET filter=no_photo | `E2E-OPS-01` | yes |
| `HOME-OPS-ACTION` | Terima barang / Keluarkan barang / Hitung stok / Tambah produk | link | `stock.receive\|stock.issue\|stock.count\|products.manage` | `owner`, `admin` | `products.create`, `stock.counts.index`, `stock.issue.create`, `stock.receive.create` | GET | `E2E-OPS-01` | yes |
| `HOME-OPS-DOCS` | Dokumen stok terakhir: nomor / Riwayat dokumen | link | `stock.view` | `owner`, `admin` | `stock.documents.index`, `stock.documents.show` | GET | `E2E-OPS-01` | yes |

## SCR-POS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `POS-OPEN-SHIFT` | Buka shift | form | `shift.own` | `owner`, `admin`, `cashier` | `shifts.store` | shift OPEN with float; audit shift.opened | `E2E-POS-01`, `FT-IDEM-01`, `FT-SHIFT-01` | yes |
| `POS-STALE-CLOSE` | Tutup shift | link | `shift.own` | `owner`, `admin`, `cashier` | `shifts.close.edit` | GET | `FT-SHIFT-02` | yes |
| `POS-STALE-CONTINUE` | Lanjutkan | button | `shift.own` | `owner`, `admin`, `cashier` | `client:dismiss-stale` | client (hidden for this session) | `FT-SHIFT-02` | yes |
| `POS-SCAN` | Scan barcode atau cari produk | scan | `pos.sell` | `owner`, `admin`, `cashier` | `catalog.lookup`, `client:scan` | cart line added or incremented (device draft) | `E2E-POS-01`, `E2E-POS-02` | yes |
| `POS-SEARCH-PICK` | Hasil pencarian | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:add-line` | cart line added | `E2E-POS-01` | yes |
| `POS-CATALOG-ADD` | Kartu produk (Tambah {produk}) | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:add-line` | cart line added or incremented (device draft), same handler as a scan | `E2E-POS-06` | yes |
| `POS-CATEGORY` | Semua / {kategori} | filter | `pos.sell` | `owner`, `admin`, `cashier` | `client:catalog-filter` | client | `E2E-POS-06` | yes |
| `POS-MULTIPLIER` | n* (jumlah untuk scan berikutnya) | shortcut | `pos.sell` | `owner`, `admin`, `cashier` | `client:set-multiplier` | client | `E2E-POS-02` | yes |
| `POS-KEY-F9` | F9 | shortcut | `pos.sell` | `owner`, `admin`, `cashier` | `client:open SCR-POS-PAY` | client | `E2E-POS-01` | yes |
| `POS-LINE-INC` | Tambah satu | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:qty-inc` | line quantity +1 (line flagged if above available stock and the outlet blocks negative stock) | `E2E-POS-01` | yes |
| `POS-LINE-DEC` | Kurangi satu | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:qty-dec` | line quantity -1; at 1 the line is removed | `E2E-POS-01` | yes |
| `POS-LINE-EDIT` | Ubah jumlah | dialog | `pos.sell` | `owner`, `admin`, `cashier` | `client:line-editor` | line quantity set | `E2E-POS-01` | yes |
| `POS-LINE-REMOVE` | Hapus {produk} | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:remove-line` | line removed | `E2E-POS-01` | yes |
| `POS-LINE-CORRECT` | Koreksi stok | dialog | `stock.count+stock.count_post` | `owner`, `admin` | `stock.corrections.store` | one-line SO document posted; balance corrected; audit | `FT-INV-02` | yes |
| `POS-CLEAR` | Kosongkan | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:clear-cart` | cart emptied (device draft) | `E2E-POS-01` | yes |
| `POS-UNKNOWN-VIEW` | {n} barang belum terdaftar | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:unknown-list` | client | `E2E-POS-05` | yes |
| `POS-UNKNOWN-REGISTER` | Daftarkan | dialog | `products.manage+products.price\|approval:products.quick_register` | `owner`, `admin`, `cashier` | `client:open SCR-QREG` | client | `E2E-POS-05` | yes |
| `POS-UNKNOWN-SEARCH` | Cari manual | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:focus-search` | client | `E2E-POS-05` | yes |
| `POS-UNKNOWN-DISMISS` | Tutup | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:dismiss-code` | code removed from the list | `E2E-POS-05` | yes |
| `POS-OPEN-RECEIPT` | Buka transaksi {nomor} | link | `pos.sell` | `owner`, `admin`, `cashier` | `sales.show` | GET | `E2E-SALES-01` | yes |
| `POS-DISCOUNT` | + Diskon | dialog | `pos.discount\|approval:pos.discount` | `owner`, `admin`, `cashier` | `client:open SCR-POS-DISCOUNT` | client | `E2E-POS-03` | yes |
| `POS-DISCOUNT-REMOVE` | Hapus diskon | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:remove-discount` | discount and its approval token removed | `E2E-POS-03` | yes |
| `POS-PAY` | Bayar | dialog | `pos.sell` | `owner`, `admin`, `cashier` | `client:open SCR-POS-PAY` | client | `E2E-POS-01` | yes |
| `POS-CART-SHEET` | {n} barang · lihat keranjang / Tutup keranjang | dialog | `pos.sell` | `owner`, `admin`, `cashier` | `client:cart-sheet` | client | `E2E-POS-06` | yes |
| `POS-PENDING-RECHECK` | Periksa lagi | button | `pos.sell` | `owner`, `admin`, `cashier` | `pos.checkout.status` | read only | `E2E-POS-04`, `FT-SALE-02` | yes |
| `POS-PRINT` | Cetak struk | button | `pos.sell` | `owner`, `admin`, `cashier` | `sales.receipt` | hidden-iframe print (PR-03) at the device paper width (?width=58\|80); the server renders the original only on the first receipt of the selling cashier, later ones SALINAN (KASIR-DEF-002, KASIR-DEF-003) | `E2E-POS-01`, `HW-03` | yes |
| `POS-REPRINT` | Cetak ulang | button | `sales.reprint` | `owner`, `admin`, `cashier` | `sales.receipt` | print with SALINAN (copy=1) at the device paper width (?width=58\|80); a voided sale also says DIBATALKAN | `E2E-POS-01`, `HW-03` | yes |
| `POS-NEW-SALE` | Transaksi baru | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:new-sale` | result panel closes; empty cart (a scan does the same, IS-16) | `E2E-POS-01` | yes |
| `POS-TAKEOVER` | Pakai tab ini | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:tab-takeover` | this tab becomes active; the other turns read-only | `E2E-POS-04` | yes |

## SCR-POS-PAY

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PAY-METHOD` | Tunai / QRIS / Transfer / Debit / Kartu kredit | toggle | `pos.sell` | `owner`, `admin`, `cashier` | `client:select-method` | client; non-cash amount defaults to the amount due | `E2E-POS-01`, `E2E-POS-03` | yes |
| `PAY-QUICK` | Uang pas / nominal cepat | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:set-tendered` | cash received set | `E2E-POS-01` | yes |
| `PAY-ADD-METHOD` | + Tambah metode lain | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:add-payment-row` | client | `E2E-POS-03` | yes |
| `PAY-REMOVE-METHOD` | Hapus metode | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:remove-payment-row` | client | `E2E-POS-03` | yes |
| `PAY-SUBMIT` | Selesaikan pembayaran | form | `pos.sell` | `owner`, `admin`, `cashier` | `pos.checkout` | one DB transaction: sale with number (BR-22), lines with name/price/cost snapshots, payments, stock movements and balances (BR-15), audit; idempotent client_uuid (BR-28) | `E2E-POS-01`, `E2E-POS-04`, `FT-SALE-01`, `FT-SALE-02` | yes |
| `PAY-BACK` | Kembali | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:close-dialog` | client; cart unchanged | `E2E-POS-01` | yes |

## SCR-POS-DISCOUNT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `DISC-APPLY` | Terapkan | form | `pos.discount\|approval:pos.discount` | `owner`, `admin`, `cashier` | `approvals.store`, `client:set-discount` | cart discount with approval token (device draft) | `E2E-POS-03`, `FT-APPR-01`, `FT-SALE-01` | yes |
| `DISC-BACK` | Kembali | button | `pos.sell` | `owner`, `admin`, `cashier` | `client:close-dialog` | client | `E2E-POS-03` | yes |

## SCR-CASHMOVE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `CASH-SUBMIT` | Simpan | form | `shift.own` | `owner`, `admin`, `cashier` | `shifts.cash-movements.store` | cash movement in the shift; expected cash changes (BR-09); audit; idempotent client_uuid | `E2E-SHIFT-01`, `FT-SHIFT-01` | yes |
| `CASH-BACK` | Kembali | button | `shift.own` | `owner`, `admin`, `cashier` | `client:close-dialog` | client | `E2E-SHIFT-01` | yes |

## SCR-QREG

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `QREG-NEW` | Simpan & tambahkan | form | `products.manage\|approval:products.quick_register` | `owner`, `admin`, `cashier` | `products.quick-store` | product + barcode (+ price); on the Kasir screen an opening count SO POSTED in the same commit (system 0, counted = Jumlah di toko sekarang; BR-32); audit; then the line is added on the calling screen; idempotent client_uuid | `E2E-INV-01`, `E2E-POS-05`, `FT-PROD-02` | yes |
| `QREG-ATTACH` | Tambahkan barcode | form | `products.manage\|approval:products.quick_register` | `owner`, `admin`, `cashier` | `products.quick-store` | barcode attached to the chosen product; audit | `E2E-POS-05`, `FT-PROD-02` | yes |
| `QREG-PRICE` | Simpan harga | form | `products.price\|approval:products.quick_register` | `owner`, `admin`, `cashier` | `products.quick-store` | price set; audit price change | `E2E-POS-05`, `FT-PROD-02` | yes |
| `QREG-BACK` | Kembali | button | `auth` | `owner`, `admin`, `cashier` | `client:close-dialog` | client; code stays in the unknown list | `E2E-POS-05` | yes |

## SCR-APPROVAL

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `APPR-SUBMIT` | Setujui | form | `auth` | `owner`, `admin`, `cashier` | `approvals.store` | single-use token bound per permissions.json approvals (TTL 300 s); audit approval.granted or approval.failed; failure counter | `E2E-POS-03`, `FT-APPR-01`, `FT-IDEM-01` | yes |
| `APPR-BACK` | Kembali | button | `auth` | `owner`, `admin`, `cashier` | `client:abort-approval` | requested action aborted, nothing saved | `E2E-POS-03` | yes |

## SCR-SHIFT-CLOSE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `CLOSE-DENOMS` | Hitung per pecahan | toggle | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `client:denominations` | client; total fills the counted amount | `E2E-SHIFT-01` | yes |
| `CLOSE-COUNT` | Lanjut | form | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.count` | count recorded (first count kept, later ones are recounts); shift COUNTED; expected and difference revealed (BR-09); audit; idempotent client_uuid | `E2E-SHIFT-01`, `FT-SHIFT-02` | yes |
| `CLOSE-BACK-POS` | Kembali berjualan | link | `shift.own` | `owner`, `admin`, `cashier` | `pos.index` | GET | `E2E-SHIFT-01` | yes |
| `CLOSE-RESUME` | Kembali berjualan | button | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.resume` | shift OPEN again; counts kept; audit | `E2E-SHIFT-01`, `FT-SHIFT-02` | yes |
| `CLOSE-RECOUNT` | Hitung ulang | button | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `client:step-1` | client; the next Lanjut is recorded as a recount | `E2E-SHIFT-01`, `FT-SHIFT-02` | yes |
| `CLOSE-SUBMIT` | Tutup shift | form | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.close` | shift CLOSED with closed_by, closed_at and frozen totals; audit; idempotent client_uuid | `E2E-SHIFT-01`, `FT-SHIFT-02` | yes |
| `CLOSE-PRINT` | Cetak rekap | button | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.print` | hidden-iframe print | `E2E-SHIFT-01`, `HW-03` | yes |
| `CLOSE-LOGOUT` | Keluar | button | `auth` | `owner`, `admin`, `cashier` | `logout` | session ends | `E2E-SHIFT-01` | yes |
| `CLOSE-NEW` | Buka shift baru | link | `shift.own` | `owner`, `admin`, `cashier` | `pos.index` | GET | `E2E-SHIFT-01` | yes |

## SCR-SHIFTS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `SHIFTS-FILTER` | Tanggal / Kasir / Status | filter | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.index` | GET with query | `E2E-SHIFT-01` | yes |
| `SHIFTS-OPEN` | Baris shift | link | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.show` | GET | `E2E-SHIFT-01`, `FT-ACL-02` | yes |
| `SHIFTS-TAB-SALES` | Penjualan | nav | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.index` | GET | `E2E-SALES-01` | yes |

## SCR-SHIFT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `SHIFT-PRINT` | Cetak rekap | button | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.print` | hidden-iframe print | `E2E-SHIFT-01` | yes |
| `SHIFT-CLOSE` | Tutup shift | link | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.close.edit` | GET | `FT-SHIFT-02` | yes |
| `SHIFT-OPEN-SALE` | Baris transaksi | link | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.show` | GET | `E2E-SALES-01` | yes |

## SCR-SALES

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `SALES-LOOKUP` | Scan struk atau ketik nomor | scan | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.show` | GET | `E2E-SALES-01`, `FT-ACL-02` | yes |
| `SALES-FILTER` | Tanggal / Kasir / Status | filter | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.index` | GET with query | `E2E-SALES-01` | yes |
| `SALES-OPEN` | Baris transaksi | link | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.show` | GET | `E2E-SALES-01` | yes |
| `SALES-TAB-SHIFTS` | Shift | nav | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.index` | GET | `E2E-SHIFT-01` | yes |
| `SALES-MORE` | Muat lebih banyak | button | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.index` | GET next cursor page | `E2E-SALES-01` | yes |

## SCR-SALE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `SALE-REPRINT` | Cetak ulang | button | `sales.reprint` | `owner`, `admin`, `cashier` | `sales.receipt` | print with SALINAN (copy=1) at the device paper width (?width=58\|80); a voided sale also says DIBATALKAN | `E2E-SALES-01`, `HW-03` | yes |
| `SALE-RETURN` | Retur | link | `sales.return\|approval:sales.return` | `owner`, `admin`, `cashier` | `sales.returns.create` | GET | `E2E-SALES-01` | yes |
| `SALE-VOID` | Batalkan transaksi | dialog | `sales.void\|approval:sales.void` | `owner`, `admin`, `cashier` | `sales.void` | one DB transaction: payments reversed into the original shift, tracked stock returned at line cost, status VOIDED, audit with approver; idempotent client_uuid | `E2E-SALES-01`, `FT-SALE-03` | yes |
| `SALE-RETURN-RECEIPT` | Struk retur {nomor} | button | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `returns.receipt` | hidden-iframe print | `E2E-SALES-01` | yes |
| `SALE-SHIFT` | Shift {nomor} | link | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | `shifts.show` | GET | `E2E-SALES-01` | yes |
| `SALE-BACK` | Kembali | link | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.index` | GET | `E2E-SALES-01` | yes |

## SCR-RETURN

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `RET-ALL` | Retur semua | button | `sales.return\|approval:sales.return` | `owner`, `admin`, `cashier` | `client:fill-max` | client; quantities set to the maximum | `E2E-SALES-01` | yes |
| `RET-SUBMIT` | Simpan retur | form | `sales.return\|approval:sales.return` | `owner`, `admin`, `cashier` | `sales.returns.store` | return document RT-..., refund in the current shift, restock movements at snapshot cost, audit; idempotent client_uuid | `E2E-SALES-01`, `FT-RET-01`, `FT-RET-02` | yes |
| `RET-PRINT` | Cetak struk retur | button | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `returns.receipt` | hidden-iframe print | `E2E-SALES-01` | yes |
| `RET-BACK` | Kembali | link | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | `sales.show` | GET | `E2E-SALES-01` | yes |

## SCR-STOCK

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `STOCK-RECEIVE` | Terima barang | link | `stock.receive` | `owner`, `admin` | `stock.receive.create` | GET | `E2E-INV-01` | yes |
| `STOCK-ISSUE` | Keluarkan | link | `stock.issue` | `owner`, `admin` | `stock.issue.create` | GET | `E2E-INV-01` | yes |
| `STOCK-COUNT` | Hitung | link | `stock.count` | `owner`, `admin` | `stock.counts.index` | GET | `E2E-INV-02` | yes |
| `STOCK-SEARCH` | Scan atau cari produk | scan | `stock.view` | `owner`, `admin` | `stock.index`, `stock.items.show` | GET | `E2E-INV-01` | yes |
| `STOCK-FILTER` | Semua / Menipis / Minus / Habis | filter | `stock.view` | `owner`, `admin` | `stock.index` | GET with filter | `E2E-INV-01` | yes |
| `STOCK-OPEN` | Baris produk | link | `stock.view` | `owner`, `admin` | `stock.items.show` | GET | `E2E-INV-01` | yes |
| `STOCK-DOCS` | Riwayat dokumen | link | `stock.view` | `owner`, `admin` | `stock.documents.index` | GET | `E2E-INV-01` | yes |
| `STOCK-MORE` | Muat lebih banyak | button | `stock.view` | `owner`, `admin` | `stock.index` | GET next page | `E2E-INV-01` | yes |

## SCR-STOCK-ITEM

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `ITEM-RECEIVE` | Terima | link | `stock.receive` | `owner`, `admin` | `stock.receive.create` | GET with this product as the first line | `E2E-INV-01` | yes |
| `ITEM-ISSUE` | Keluarkan | link | `stock.issue` | `owner`, `admin` | `stock.issue.create` | GET with this product as the first line | `E2E-INV-01` | yes |
| `ITEM-COUNT` | Hitung produk ini | button | `stock.count` | `owner`, `admin` | `stock.counts.store` | count DRAFT with this product; audit | `E2E-INV-02`, `FT-IDEM-01` | yes |
| `ITEM-DOC` | Baris riwayat | link | `stock.view` | `owner`, `admin` | `sales.show`, `stock.documents.show` | GET | `E2E-INV-01` | yes |
| `ITEM-EDIT` | Ubah produk | link | `products.manage` | `owner`, `admin` | `products.edit` | GET | `E2E-PROD-01` | yes |
| `ITEM-MORE` | Muat lebih banyak | button | `stock.view` | `owner`, `admin` | `stock.items.show` | GET next page | `E2E-INV-01` | yes |

## SCR-RECEIVE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `RCV-SCAN` | Scan atau cari produk | scan | `stock.receive` | `owner`, `admin` | `catalog.lookup`, `client:add-line` | line added or +1 in the line unit; device draft saved | `E2E-INV-01` | yes |
| `RCV-UNIT` | Satuan / kemasan | toggle | `stock.receive` | `owner`, `admin` | `client:line-unit` | client; conversion shown '= {n} pcs' | `E2E-INV-01` | yes |
| `RCV-LINE-REMOVE` | Hapus baris | button | `stock.receive` | `owner`, `admin` | `client:remove-line` | line removed from the draft | `E2E-INV-01` | yes |
| `RCV-REGISTER` | Daftarkan | dialog | `products.manage` | `owner`, `admin` | `client:open SCR-QREG` | client | `E2E-INV-01` | yes |
| `RCV-SUBMIT` | Simpan penerimaan | form | `stock.receive` | `owner`, `admin` | `stock.receive.store` | TB-... document; movements +qty/+value (BR-15); last purchase cost; audit; idempotent client_uuid | `E2E-INV-01`, `FT-INV-01` | yes |
| `RCV-DISCARD` | Hapus draf | button | `stock.receive` | `owner`, `admin` | `client:discard-draft` | device draft cleared | `E2E-INV-01` | yes |
| `RCV-AGAIN` | Terima barang lagi | button | `stock.receive` | `owner`, `admin` | `client:new-draft` | client | `E2E-INV-01` | yes |
| `RCV-VIEW-DOC` | Lihat dokumen | link | `stock.view` | `owner`, `admin` | `stock.documents.show` | GET | `E2E-INV-01` | yes |

## SCR-ISSUE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `ISS-SCAN` | Scan atau cari produk | scan | `stock.issue` | `owner`, `admin` | `catalog.lookup`, `client:add-line` | line added or +1; device draft saved | `E2E-INV-01` | yes |
| `ISS-UNIT` | Satuan / kemasan | toggle | `stock.issue` | `owner`, `admin` | `client:line-unit` | client | `E2E-INV-01` | yes |
| `ISS-LINE-REMOVE` | Hapus baris | button | `stock.issue` | `owner`, `admin` | `client:remove-line` | line removed from the draft | `E2E-INV-01` | yes |
| `ISS-SUBMIT` | Simpan pengeluaran | form | `stock.issue` | `owner`, `admin` | `stock.issue.store` | BK-... document; movements -qty/-value (BR-15); audit; idempotent client_uuid | `E2E-INV-01`, `FT-INV-01` | yes |
| `ISS-DISCARD` | Hapus draf | button | `stock.issue` | `owner`, `admin` | `client:discard-draft` | device draft cleared | `E2E-INV-01` | yes |
| `ISS-VIEW-DOC` | Lihat dokumen | link | `stock.view` | `owner`, `admin` | `stock.documents.show` | GET | `E2E-INV-01` | yes |

## SCR-COUNTS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `COUNTS-START` | Mulai hitung | form | `stock.count` | `owner`, `admin` | `stock.counts.store` | count DRAFT SO-... (number reserved, BR-22); audit | `E2E-INV-02`, `FT-IDEM-01`, `FT-INV-02` | yes |
| `COUNTS-FILTER` | Draf / Diposting / Dibatalkan | filter | `stock.count` | `owner`, `admin` | `stock.counts.index` | GET with status | `E2E-INV-02` | yes |
| `COUNTS-OPEN` | Baris hitung | link | `stock.count` | `owner`, `admin` | `stock.counts.show` | GET | `E2E-INV-02` | yes |
| `COUNTS-MORE` | Muat lebih banyak | button | `stock.count` | `owner`, `admin` | `stock.counts.index` | GET next page | `E2E-INV-02` | yes |

## SCR-COUNT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `COUNT-SCAN` | Scan barang yang dihitung | scan | `stock.count` | `owner`, `admin` | `stock.counts.lines.upsert`, `client:count-line` | line +1 counted (or + pack); saved per line with system_qty_at_count, counted_by, counted_at (BR-16) | `E2E-INV-02`, `FT-EDIT-01`, `FT-INV-02` | yes |
| `COUNT-QTY` | Dihitung | form | `stock.count` | `owner`, `admin` | `stock.counts.lines.upsert` | counted quantity and snapshot updated (debounced 500 ms) | `E2E-INV-02`, `FT-EDIT-01`, `FT-INV-02` | yes |
| `COUNT-REMOVE` | Hapus baris | button | `stock.count` | `owner`, `admin` | `stock.counts.lines.destroy` | line deleted (undo re-saves it) | `E2E-INV-02` | yes |
| `COUNT-UNCOUNTED` | {n} belum dihitung | button | `stock.count` | `owner`, `admin` | `client:uncounted-list` | client; read-only list of active tracked products in scope without a line | `E2E-INV-02` | yes |
| `COUNT-REGISTER` | Daftarkan | dialog | `products.manage` | `owner`, `admin` | `client:open SCR-QREG` | client | `FT-PROD-02` | yes |
| `COUNT-REVIEW` | Tinjau selisih | button | `stock.count_post` | `owner`, `admin` | `stock.counts.review`, `stock.counts.show` | opens the review stage once (audit), then GET review data: system at count, counted, difference, effect on the current balance; later changes of lines are audited; idempotent client_uuid | `E2E-INV-02` | yes |
| `COUNT-POST` | Posting penyesuaian | form | `stock.count_post` | `owner`, `admin` | `stock.counts.post` | delta movements per line; status POSTED; audit; idempotent client_uuid | `E2E-INV-02`, `FT-INV-02` | yes |
| `COUNT-BACK` | Kembali | button | `stock.count` | `owner`, `admin` | `client:step-counting` | client | `E2E-INV-02` | yes |
| `COUNT-CANCEL` | Batalkan hitungan | dialog | `stock.count` | `owner`, `admin` | `stock.counts.cancel` | status CANCELLED; audit | `FT-INV-02` | yes |
| `COUNT-RELOAD` | Muat ulang | button | `stock.count` | `owner`, `admin` | `stock.counts.show` | GET the sheet; local values replaced by the server's | `E2E-INV-02` | yes |

## SCR-DOCS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `DOCS-FILTER` | Jenis / Tanggal | filter | `stock.view` | `owner`, `admin` | `stock.documents.index` | GET with query | `E2E-INV-01` | yes |
| `DOCS-OPEN` | Baris dokumen | link | `stock.view` | `owner`, `admin` | `stock.documents.show` | GET | `E2E-INV-01` | yes |
| `DOCS-MORE` | Muat lebih banyak | button | `stock.view` | `owner`, `admin` | `stock.documents.index` | GET next page | `E2E-INV-01` | yes |

## SCR-DOC

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `DOC-ITEM` | Baris produk | link | `stock.view` | `owner`, `admin` | `stock.items.show` | GET | `E2E-INV-01` | yes |
| `DOC-CANCEL` | Batal penerimaan | form | `stock.receive_cancel\|approval:stock.receive_cancel` | `owner`, `admin` | `approvals.store`, `stock.documents.cancel` | BK-... reason batal_penerimaan removing every TB line at its own quantity and value; TB CANCELLED; last purchase cost from the latest posted costed receipt; audit; idempotent client_uuid | `E2E-INV-01`, `FT-INV-01` | yes |
| `DOC-SUPPLIER-RETURN` | Retur ke pemasok | link | `stock.issue` | `owner`, `admin` | `stock.issue.create` | GET with receipt; the issue draft gets reason Retur ke pemasok and the receipt number | `E2E-INV-01` | yes |
| `DOC-SOURCE` | Dokumen asal / Dibatalkan dengan | link | `stock.view` | `owner`, `admin` | `stock.documents.show` | GET | `E2E-INV-01` | yes |
| `DOC-BACK` | Kembali | link | `stock.view` | `owner`, `admin` | `stock.documents.index` | GET | `E2E-INV-01` | yes |

## SCR-PRODUCTS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PROD-SEARCH` | Scan atau cari produk | scan | `products.view` | `owner`, `admin` | `products.edit`, `products.index` | GET | `E2E-PROD-01` | yes |
| `PROD-FILTER` | Kategori / Aktif / Nonaktif / Belum ada harga / Belum ada foto | filter | `products.view` | `owner`, `admin` | `products.index` | GET with filter | `E2E-PROD-01` | yes |
| `PROD-SORT` | Urutkan: Produk / Harga jual / Stok | filter | `products.view` | `owner`, `admin` | `products.index` | GET with sort; the server sorts and paginates, and No. counts from the page offset (COMMON-STANDARD 5.4) | `E2E-PROD-01`, `FT-LIST-01` | yes |
| `PROD-ADD` | Tambah produk | link | `products.manage` | `owner`, `admin` | `products.create` | GET | `E2E-PROD-01` | yes |
| `PROD-OPEN` | Baris produk | link | `products.manage` | `owner`, `admin` | `products.edit` | GET | `E2E-PROD-01` | yes |
| `PROD-TOGGLE` | Nonaktifkan / Aktifkan | button | `products.manage` | `owner`, `admin` | `products.toggle` | active flag (BR-21); audit | `E2E-PROD-01`, `FT-PROD-01` | yes |
| `PROD-IMPORT` | Impor | link | `products.import` | `owner`, `admin` | `products.import.create` | GET | `FT-IMPORT-01` | yes |
| `PROD-CATEGORIES` | Kategori | link | `categories.manage` | `owner`, `admin` | `categories.index` | GET | `FT-PROD-01` | yes |
| `PROD-MORE` | Muat lebih banyak | button | `products.view` | `owner`, `admin` | `products.index` | GET next cursor page | `E2E-PROD-01` | yes |

## SCR-PRODUCT-FORM

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PF-BARCODE-ADD` | Tambah (barcode) | scan | `products.manage` | `owner`, `admin` | `catalog.lookup`, `client:add-barcode` | client chip | `E2E-PROD-01`, `FT-PROD-01` | yes |
| `PF-BARCODE-REMOVE` | Hapus barcode {kode} | button | `products.manage` | `owner`, `admin` | `client:remove-barcode` | client (applied on save) | `E2E-PROD-01` | yes |
| `PF-PHOTO-CAMERA` | Ambil foto | button | `products.manage` | `owner`, `admin` | `client:photo-camera` | as PF-PHOTO-PICK | `E2E-PROD-01` | yes |
| `PF-PHOTO-PICK` | Pilih foto / Ganti foto | button | `products.manage` | `owner`, `admin` | `client:photo-pick` | client preview marked 'Baru', sent with PF-SAVE | `E2E-PROD-01`, `FT-PHOTO-01` | yes |
| `PF-PHOTO-REMOVE` | Hapus foto / Batalkan foto baru / Urungkan hapus | button | `products.manage` | `owner`, `admin` | `client:photo-remove` | client; applied by PF-SAVE, which clears the reference (app:prune deletes unreferenced files after 24 hours) | `E2E-PROD-01`, `FT-PHOTO-01` | yes |
| `PF-PACK` | Kemasan (opsional) | toggle | `products.manage` | `owner`, `admin` | `client:pack-section` | client (applied on save) | `E2E-PROD-01`, `FT-PROD-02` | yes |
| `PF-CATEGORY-NEW` | + Kategori baru | dialog | `categories.manage` | `owner`, `admin` | `categories.store` | category created; audit; selected in the form, every other value kept | `E2E-PROD-01`, `FT-IDEM-01`, `FT-PROD-01` | yes |
| `PF-SAVE` | Simpan | form | `products.manage` | `owner`, `admin` | `products.store`, `products.update` | product, barcodes, pack and photo saved; audit with old and new price; product.photo_set or product.photo_removed | `E2E-PROD-01`, `FT-EDIT-01`, `FT-IDEM-01`, `FT-PROD-01` | yes |
| `PF-SAVE-NEXT` | Simpan & tambah lagi | form | `products.manage` | `owner`, `admin` | `products.store` | as PF-SAVE | `E2E-PROD-01`, `FT-IDEM-01` | yes |
| `PF-TOGGLE` | Nonaktifkan produk / Aktifkan produk | button | `products.manage` | `owner`, `admin` | `products.toggle` | active flag; audit | `FT-PROD-01` | yes |
| `PF-STOCK` | Lihat kartu stok | link | `stock.view` | `owner`, `admin` | `stock.items.show` | GET | `E2E-PROD-01` | yes |
| `PROD-LABELS` | Cetak label | dialog | `products.view` | `owner`, `admin` | `products.labels` | GET print view in the hidden iframe (PR-03); nothing saved | `E2E-PROD-01`, `FT-PROD-01` | yes |
| `PF-BACK` | Kembali | link | `products.view` | `owner`, `admin` | `products.index` | GET | `E2E-PROD-01` | yes |

## SCR-CATEGORIES

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `CAT-ADD` | Tambah kategori | form | `categories.manage` | `owner`, `admin` | `categories.store` | category created; audit | `FT-IDEM-01`, `FT-PROD-01` | yes |
| `CAT-RENAME` | Ubah | form | `categories.manage` | `owner`, `admin` | `categories.update` | renamed; audit | `FT-EDIT-01`, `FT-PROD-01` | yes |
| `CAT-TOGGLE` | Nonaktifkan / Aktifkan | button | `categories.manage` | `owner`, `admin` | `categories.toggle` | active flag (products keep it; hidden from pickers); audit | `FT-PROD-01` | yes |

## SCR-IMPORT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `IMP-TEMPLATE` | Unduh template | button | `products.import` | `owner`, `admin` | `products.import.template` | XLSX download (simple-excel): headers and two synthetic example rows; the same columns are accepted as CSV | `FT-IMPORT-01` | yes |
| `IMP-PREVIEW` | Periksa file | form | `products.import` | `owner`, `admin` | `products.import.preview` | nothing saved; preview token (30 min) | `FT-IMPORT-01` | yes |
| `IMP-COMMIT` | Impor {n} produk | form | `products.import` | `owner`, `admin` | `products.import.store` | categories created if missing, products, barcodes; opening stock as TB 'Stok awal (impor)' when quantities given; audit; idempotent by preview token | `FT-IMPORT-01` | yes |
| `IMP-RESET` | Ganti file | button | `products.import` | `owner`, `admin` | `client:reset-import` | client | `FT-IMPORT-01` | yes |

## SCR-REPORTS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `RPT-PERIOD` | Periode | filter | `reports.view` | `owner`, `admin` | `reports.index` | GET with from and to | `E2E-RPT-01`, `FT-RPT-01` | yes |
| `RPT-TAB` | Ringkasan / Produk / Pembayaran / Kasir & shift / Kas masuk/keluar / Retur & batal / Stok / Laba kotor | nav | `reports.view` | `owner`, `admin` | `reports.index` | GET with tab | `E2E-RPT-01`, `FT-RPT-01` | yes |
| `RPT-OUTLET` | Outlet | filter | `reports.view` | `owner`, `admin` | `reports.index` | GET with outlet | `FT-ACL-02` | **DIPOTONG** |
| `RPT-EXPORT` | Unduh CSV | button | `reports.view` | `owner`, `admin` | `reports.export` | CSV download (UTF-8 with BOM, semicolon separated for Excel id-ID) | `FT-RPT-01` | yes |
| `RPT-PRINT` | Cetak | button | `reports.view` | `owner`, `admin` | `client:print` | browser print with the print stylesheet | `E2E-RPT-01` | yes |
| `RPT-DRILL` | Baris laporan | link | `reports.view` | `owner`, `admin` | `sales.index`, `sales.show`, `shifts.show`, `stock.items.show` | GET | `E2E-RPT-01` | yes |

## SCR-ADMIN

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `ADM-OUTLET` | Outlet & struk | link | `settings.manage` | `owner` | `admin.outlet.edit` | GET | `E2E-ADMIN-01` | yes |
| `ADM-PAY` | Metode pembayaran | link | `settings.manage` | `owner` | `admin.payment-methods.index` | GET | `E2E-ADMIN-01` | yes |
| `ADM-UNITS` | Satuan | link | `settings.manage` | `owner` | `admin.units.index` | GET | `E2E-ADMIN-01` | yes |
| `ADM-USERS` | Pengguna | link | `users.manage` | `owner` | `admin.users.index` | GET | `E2E-ADMIN-01` | yes |
| `ADM-AUDIT` | Log aktivitas | link | `audit.view` | `owner` | `admin.audit.index` | GET | `FT-AUDIT-01` | yes |
| `ADM-BACKUP` | Backup & pemulihan | link | `backup.manage` | `owner` | `admin.backup.index` | GET | `E2E-BACKUP-01`, `FT-BACKUP-01` | yes |

## SCR-ADMIN-OUTLET

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `OUT-SAVE` | Simpan | form | `settings.manage` | `owner` | `admin.outlet.update` | outlet settings; audit | `E2E-ADMIN-01`, `FT-ADMIN-01`, `FT-EDIT-01` | yes |
| `OUT-TEST-RECEIPT` | Cetak struk uji | button | `settings.manage` | `owner` | `device.test-receipt` | hidden-iframe print with the saved receipt text | `HW-03` | yes |

## SCR-ADMIN-PAY

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PM-ADD` | Tambah metode | form | `settings.manage` | `owner` | `admin.payment-methods.store` | method created; audit | `FT-ADMIN-01`, `FT-IDEM-01` | yes |
| `PM-EDIT` | Ubah | form | `settings.manage` | `owner` | `admin.payment-methods.update` | updated; audit | `FT-ADMIN-01`, `FT-EDIT-01` | yes |
| `PM-TOGGLE` | Nonaktifkan / Aktifkan | button | `settings.manage` | `owner` | `admin.payment-methods.toggle` | active flag; history unchanged; audit | `FT-ADMIN-01` | yes |

## SCR-ADMIN-UNITS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `UNIT-ADD` | Tambah satuan | form | `settings.manage` | `owner` | `admin.units.store` | unit created; audit | `FT-ADMIN-01`, `FT-IDEM-01` | yes |
| `UNIT-EDIT` | Ubah | form | `settings.manage` | `owner` | `admin.units.update` | updated; audit | `FT-ADMIN-01`, `FT-EDIT-01` | yes |

## SCR-USERS

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `USR-ADD` | Tambah pengguna | link | `users.manage` | `owner` | `admin.users.create` | GET | `E2E-ADMIN-01` | yes |
| `USR-FILTER` | Peran / Status / Tanpa PIN | filter | `users.manage` | `owner` | `admin.users.index` | GET with filter | `E2E-ADMIN-01` | yes |
| `USR-OPEN` | Baris pengguna | link | `users.manage` | `owner` | `admin.users.edit` | GET | `E2E-ADMIN-01`, `FT-ACL-02` | yes |

## SCR-USER-FORM

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `USR-SAVE` | Simpan | form | `users.manage` | `owner` | `admin.users.store`, `admin.users.update` | create: user with a temporary password shown once and must_change_password; update: role or outlet changes end that user's sessions; audit | `E2E-ADMIN-01`, `FT-ACL-02`, `FT-ADMIN-01`, `FT-EDIT-01`, `FT-IDEM-01` | yes |
| `USR-COPY` | Salin | button | `users.manage` | `owner` | `client:clipboard` | client | `E2E-ADMIN-01` | yes |
| `USR-RESET` | Reset kata sandi | dialog | `users.manage` | `owner` | `admin.users.reset-password` | new temporary password shown once; must_change_password; sessions ended; audit | `E2E-ADMIN-01`, `FT-ADMIN-01` | yes |
| `USR-TOGGLE` | Nonaktifkan pengguna / Aktifkan pengguna | dialog | `users.manage` | `owner` | `admin.users.toggle` | active flag; sessions ended; audit | `E2E-ADMIN-01`, `FT-ADMIN-01` | yes |
| `USR-BACK` | Kembali | link | `users.manage` | `owner` | `admin.users.index` | GET | `E2E-ADMIN-01` | yes |

## SCR-AUDIT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `AUD-FILTER` | Tanggal / Pengguna / Jenis | filter | `audit.view` | `owner` | `admin.audit.index` | GET with query; rows expand to show details | `FT-AUDIT-01` | yes |
| `AUD-MORE` | Muat lebih banyak | button | `audit.view` | `owner` | `admin.audit.index` | GET next cursor page | `FT-AUDIT-01` | yes |

## SCR-BACKUP

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `BKP-NOW` | Buat backup sekarang | button | `backup.manage` | `owner` | `admin.backup.store` | backup run QUEUED for the ops worker (docs/09 §6.3); ops event | `E2E-BACKUP-01`, `FT-BACKUP-01`, `FT-BACKUP-02` | yes |
| `BKP-SAVE` | Simpan ke drive eksternal | button | `backup.manage` | `owner` | `admin.backup.download`, `admin.backup.link`, `admin.backup.transfers.store` | system save dialog; streamed write; FILE_VERIFIED or TRANSFER_FAILED recorded | `E2E-BACKUP-01`, `FT-BACKUP-01` | yes |
| `BKP-DOWNLOAD` | Unduh berkas | button | `backup.manage` | `owner` | `admin.backup.download`, `admin.backup.link`, `admin.backup.transfers.store` | browser download; STARTED recorded; a note that the file must be moved to the drive and checked | `E2E-BACKUP-01`, `FT-BACKUP-01` | yes |
| `BKP-CHECK` | Periksa berkas di drive | button | `backup.manage` | `owner` | `admin.backup.transfers.store` | FILE_VERIFIED or TRANSFER_FAILED recorded | `E2E-BACKUP-01` | yes |
| `BKP-CONFIRM-EXT` | Berkas ini tersimpan di drive eksternal | form | `backup.manage` | `owner` | `admin.backup.transfers.store` | EXTERNAL_CONFIRMED with time and Owner | `E2E-BACKUP-01`, `FT-BACKUP-01` | yes |
| `BKP-KEY` | Atur kunci backup | link | `backup.manage` | `owner` | `admin.backup.key.edit` | GET (password confirmation first) | `FT-BACKUP-01` | yes |
| `RCV-OPEN` | Pulihkan dari backup | button | `backup.manage` | `owner` | `client:recovery-start` | client: opens the start form (package from the history or from a drive, mode, recovery code); BKP-UPLOAD and RCV-START work inside it | `E2E-BACKUP-01`, `FT-RECOVERY-01` | yes |

## SCR-BACKUP-KEY

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `BKP-KEY-SAVE` | Simpan kunci | form | `backup.manage` | `owner` | `admin.backup.key.store` | new active key (public key, salt, limits, key_id); older keys kept for older packages; audit backup.key_set | `FT-BACKUP-01` | yes |

## SCR-RECOVERY

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `BKP-UPLOAD` | Pilih berkas dari drive | form | `backup.manage` | `owner` | `admin.backup.uploads.chunk`, `admin.backup.uploads.complete`, `admin.backup.uploads.store` | package stored in incoming/ for validation | `FT-BACKUP-03` | yes |
| `RCV-START` | Periksa backup | form | `backup.manage` | `owner` | `admin.recovery.store` | recovery request; the ops worker validates the package (docs/09 §9 step 2) | `FT-BACKUP-03`, `FT-RECOVERY-01` | yes |
| `RCV-CONFIRM` | Pulihkan sekarang | form | `backup.manage` | `owner` | `admin.recovery.confirm` | maintenance, pre-recovery backup, isolated restore, validation, numbering reconciliation, switch keeping the previous database (docs/09 §9) | `FT-RECOVERY-01`, `FT-RECOVERY-02` | yes |
| `RCV-DRILL` | Mulai uji pemulihan | button | `backup.manage` | `owner` | `admin.recovery.confirm` | restore into a temporary database and folder, validate, remove; live data untouched (docs/09 §9.1) | `FT-RECOVERY-01` | yes |
| `RCV-CANCEL` | Batalkan | button | `backup.manage` | `owner` | `admin.recovery.cancel` | request cancelled; an uploaded file is kept until it expires | `FT-RECOVERY-02` | yes |

## SCR-MAINTENANCE

No actions.

## SCR-ACCOUNT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `ACC-PROFILE` | Simpan | form | `auth` | `owner`, `admin`, `cashier` | `profile.update` | name updated; audit | `FT-AUTH-02`, `FT-EDIT-01` | yes |
| `ACC-NAV-PASSWORD` | Kata sandi | nav | `auth` | `owner`, `admin`, `cashier` | `user-password.edit` | GET | `FT-AUTH-02` | yes |
| `ACC-PASSWORD` | Ganti kata sandi | form | `auth` | `owner`, `admin`, `cashier` | `user-password.update` | hash updated; other sessions end; audit | `FT-AUTH-02` | yes |
| `ACC-PIN` | Simpan PIN | form | `approvals.give` | `owner`, `admin` | `pin.update` | PIN hash; failure counter and lock reset; audit pin.changed | `FT-APPR-01` | yes |
| `ACC-NAV-2FA` | Keamanan | nav | `auth` | `owner`, `admin`, `cashier` | `two-factor.show` | GET | `FT-AUTH-03` | yes |
| `ACC-CONFIRM-PASSWORD` | Konfirmasi kata sandi | form | `auth` | `owner`, `admin`, `cashier` | `password.confirm.store` | password confirmed for 3 hours | `FT-AUTH-03` | yes |
| `ACC-2FA-ENABLE` | Aktifkan verifikasi dua langkah | form | `auth` | `owner`, `admin`, `cashier` | `two-factor.confirm`, `two-factor.enable` | 2FA secret stored and confirmed; recovery codes shown; audit | `FT-AUTH-03`, `FT-AUTH-04` | yes |
| `ACC-2FA-DISABLE` | Nonaktifkan | dialog | `auth` | `owner`, `admin`, `cashier` | `two-factor.disable` | 2FA removed; audit | `FT-AUTH-03`, `FT-AUTH-04` | yes |
| `ACC-2FA-CODES` | Lihat kode pemulihan / Buat ulang | button | `auth` | `owner`, `admin`, `cashier` | `two-factor.recovery-codes`, `two-factor.regenerate-recovery-codes` | read or replace recovery codes; audit on regenerate | `FT-AUTH-03` | yes |

## SCR-DEVICE

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `DEV-SCAN-TEST` | Kotak uji scanner | device | `auth` | `owner`, `admin`, `cashier` | `client:scan-diagnostics` | client: code, payload length, minimum and maximum gap between keys, detected suffix, whether a duplicate read was suppressed; suggested burst gap; nothing stored or sent (IS-23) | `E2E-DEVICE-01`, `HW-01`, `HW-02` | yes |
| `DEV-SETTINGS` | Scanner terpasang / Kecepatan scanner / Lebar kertas / Cetak struk otomatis | toggle | `auth` | `owner`, `admin`, `cashier` | `client:device-settings` | client (localStorage kasir.device.v1) | `E2E-DEVICE-01` | yes |
| `DEV-SOUND` | Bunyi saat scan | toggle | `auth` | `owner`, `admin`, `cashier` | `client:device-settings` | client | `E2E-DEVICE-01` | yes |
| `DEV-TEST-RECEIPT` | Cetak struk uji | button | `auth` | `owner`, `admin`, `cashier` | `device.test-receipt` | hidden-iframe print at the chosen width | `E2E-DEVICE-01`, `HW-03` | yes |
| `DEV-INSTALL` | Pasang aplikasi | button | `auth` | `owner`, `admin`, `cashier` | `client:pwa-install` | installed web-app icon (no offline mode) | `HW-06` | yes |

## SCR-PRINT

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `PRINT-MANUAL` | Cetak | button | `auth` | `owner`, `admin`, `cashier` | `client:print` | browser print | `HW-03` | yes |

## SCR-ERROR

| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |
|---|---|---|---|---|---|---|---|---|
| `ERR-HOME` | Ke halaman awal | link | `auth` | `owner`, `admin`, `cashier` | `landing` | GET | `E2E-ROLE-01`, `FT-ACL-01` | yes |
| `ERR-RELOAD` | Muat ulang | button | `public` | `public` | `client:reload` | client | `E2E-POS-04` | yes |
| `ERR-LOGIN` | Masuk lagi | link | `guest` | `guest` | `login` | GET | `E2E-AUTH-01` | yes |

## Routes

| Route | Method | Path | Permission | Roles | Priority | Used by |
|---|---|---|---|---|---|---|
| `login` | GET | `/login` | `guest` | `guest` | P1 | `ERR-LOGIN` |
| `login.store` | POST | `/login` | `guest` | `guest` | P1 | `LOGIN-SUBMIT` |
| `logout` | POST | `/logout` | `auth` | `owner`, `admin`, `cashier` | P1 | `CLOSE-LOGOUT`, `PWD-REQ-LOGOUT`, `SHELL-LOGOUT` |
| `two-factor.login` | GET | `/two-factor-challenge` | `guest` | `guest` | P1 | system |
| `two-factor.login.store` | POST | `/two-factor-challenge` | `guest` | `guest` | P1 | `TFA-SUBMIT` |
| `password.confirm` | GET | `/user/confirm-password` | `auth` | `owner`, `admin`, `cashier` | P1 | system |
| `password.confirm.store` | POST | `/user/confirm-password` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-CONFIRM-PASSWORD` |
| `profile.edit` | GET | `/settings/profile` | `auth` | `owner`, `admin`, `cashier` | P1 | `CMDK-NAV`, `SHELL-PROFILE` |
| `profile.update` | PATCH | `/settings/profile` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-PROFILE` |
| `user-password.edit` | GET | `/settings/password` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-NAV-PASSWORD` |
| `user-password.update` | PUT | `/settings/password` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-PASSWORD` |
| `two-factor.show` | GET | `/settings/two-factor` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-NAV-2FA` |
| `two-factor.enable` | POST | `/user/two-factor-authentication` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-2FA-ENABLE` |
| `two-factor.confirm` | POST | `/user/confirmed-two-factor-authentication` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-2FA-ENABLE` |
| `two-factor.disable` | DELETE | `/user/two-factor-authentication` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-2FA-DISABLE` |
| `two-factor.qr-code` | GET | `/user/two-factor-qr-code` | `auth` | `owner`, `admin`, `cashier` | P1 | system |
| `two-factor.recovery-codes` | GET | `/user/two-factor-recovery-codes` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-2FA-CODES` |
| `two-factor.regenerate-recovery-codes` | POST | `/user/two-factor-recovery-codes` | `auth` | `owner`, `admin`, `cashier` | P1 | `ACC-2FA-CODES` |
| `up` | GET | `/up` | `public` | `public` | P1 | system |
| `version` | GET | `/version` | `public` | `public` | P1 | system |
| `landing` | GET | `/` | `auth` | `owner`, `admin`, `cashier` | P1 | `ERR-HOME` |
| `password.required.edit` | GET | `/password/required` | `auth` | `owner`, `admin`, `cashier` | P1 | system |
| `password.required.update` | PUT | `/password/required` | `auth` | `owner`, `admin`, `cashier` | P1 | `PWD-REQ-SUBMIT` |
| `dashboard` | GET | `/dashboard` | `reports.view` | `owner`, `admin` | P1 | `CMDK-NAV`, `HOME-PERIOD`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-HOME` |
| `search` | GET | `/search` | `auth` | `owner`, `admin`, `cashier` | P1 | `CMDK-QUERY` |
| `outlet.switch` | POST | `/outlet/switch` | `auth` | `owner`, `admin`, `cashier` | P2 | **DIPOTONG**, `SHELL-OUTLET-SWITCH` |
| `catalog.index` | GET | `/catalog` | `pos.sell\|stock.view\|products.view` | `owner`, `admin`, `cashier` | P1 | system |
| `catalog.lookup` | GET | `/catalog/lookup` | `pos.sell\|stock.view\|products.view` | `owner`, `admin`, `cashier` | P1 | `ISS-SCAN`, `PF-BARCODE-ADD`, `POS-SCAN`, `RCV-SCAN` |
| `pos.index` | GET | `/pos` | `pos.sell` | `owner`, `admin`, `cashier` | P1 | `CLOSE-BACK-POS`, `CLOSE-NEW`, `CMDK-NAV`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-POS` |
| `pos.checkout` | POST | `/pos/checkout` | `pos.sell` | `owner`, `admin`, `cashier` | P1 | `PAY-SUBMIT` |
| `pos.checkout.status` | GET | `/pos/checkout/{clientUuid}` | `pos.sell` | `owner`, `admin`, `cashier` | P1 | `POS-PENDING-RECHECK` |
| `approvals.store` | POST | `/approvals` | `auth` | `owner`, `admin`, `cashier` | P1 | `APPR-SUBMIT`, `DISC-APPLY`, `DOC-CANCEL` |
| `shifts.index` | GET | `/shifts` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `CMDK-NAV`, `HOME-ATTN-CASH`, `HOME-KPI-CASH`, `HOME-SHIFT-MORE`, `SALES-TAB-SHIFTS`, `SHELL-NAV-SUB`, `SHIFTS-FILTER` |
| `shifts.store` | POST | `/shifts` | `shift.own` | `owner`, `admin`, `cashier` | P1 | `POS-OPEN-SHIFT` |
| `shifts.show` | GET | `/shifts/{shift}` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `HOME-ATTN-CASH`, `HOME-OPEN-SHIFT`, `RPT-DRILL`, `SALE-SHIFT`, `SHELL-SHIFT-SUMMARY`, `SHIFTS-OPEN` |
| `shifts.print` | GET | `/shifts/{shift}/print` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `CLOSE-PRINT`, `SHIFT-PRINT` |
| `shifts.cash-movements.store` | POST | `/shifts/{shift}/cash-movements` | `shift.own` | `owner`, `admin`, `cashier` | P1 | `CASH-SUBMIT` |
| `shifts.close.edit` | GET | `/shifts/{shift}/close` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `POS-STALE-CLOSE`, `SHELL-SHIFT-CLOSE`, `SHIFT-CLOSE` |
| `shifts.count` | POST | `/shifts/{shift}/count` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `CLOSE-COUNT` |
| `shifts.resume` | POST | `/shifts/{shift}/resume` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `CLOSE-RESUME` |
| `shifts.close` | POST | `/shifts/{shift}/close` | `shift.own\|shift.manage` | `owner`, `admin`, `cashier` | P1 | `CLOSE-SUBMIT` |
| `sales.index` | GET | `/sales` | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | P1 | `CMDK-ACTION`, `CMDK-NAV`, `HOME-KPI-COUNT`, `HOME-RECENT-MORE`, `RPT-DRILL`, `SALE-BACK`, `SALES-FILTER`, `SALES-MORE`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-SALES`, `SHELL-NAV-SUB`, `SHIFTS-TAB-SALES` |
| `sales.show` | GET | `/sales/{number}` | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | P1 | `CMDK-RECORD`, `HOME-RECENT-OPEN`, `ITEM-DOC`, `POS-OPEN-RECEIPT`, `RET-BACK`, `RPT-DRILL`, `SALES-LOOKUP`, `SALES-OPEN`, `SHIFT-OPEN-SALE` |
| `sales.receipt` | GET | `/sales/{number}/receipt` | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | P1 | `POS-PRINT`, `POS-REPRINT`, `SALE-REPRINT` |
| `sales.void` | POST | `/sales/{number}/void` | `sales.void\|approval:sales.void` | `owner`, `admin`, `cashier` | P1 | `SALE-VOID` |
| `sales.returns.create` | GET | `/sales/{number}/return` | `sales.return\|approval:sales.return` | `owner`, `admin`, `cashier` | P1 | `SALE-RETURN` |
| `sales.returns.store` | POST | `/sales/{number}/returns` | `sales.return\|approval:sales.return` | `owner`, `admin`, `cashier` | P1 | `RET-SUBMIT` |
| `returns.receipt` | GET | `/returns/{number}/receipt` | `pos.sell\|sales.view_all` | `owner`, `admin`, `cashier` | P1 | `RET-PRINT`, `SALE-RETURN-RECEIPT` |
| `stock.index` | GET | `/stock` | `stock.view` | `owner`, `admin` | P1 | `CMDK-NAV`, `HOME-ATTN-LOW`, `HOME-ATTN-NEG`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-STOCK`, `SHELL-NAV-SUB`, `STOCK-FILTER`, `STOCK-MORE`, `STOCK-SEARCH` |
| `stock.items.show` | GET | `/stock/items/{product}` | `stock.view` | `owner`, `admin` | P1 | `CMDK-RECORD`, `DOC-ITEM`, `ITEM-MORE`, `PF-STOCK`, `RPT-DRILL`, `STOCK-OPEN`, `STOCK-SEARCH` |
| `stock.receive.create` | GET | `/stock/receive` | `stock.receive` | `owner`, `admin` | P1 | `CMDK-ACTION`, `CMDK-NAV`, `HOME-OPS-ACTION`, `HOME-SETUP`, `ITEM-RECEIVE`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-SUB`, `STOCK-RECEIVE` |
| `stock.receive.store` | POST | `/stock/receive` | `stock.receive` | `owner`, `admin` | P1 | `RCV-SUBMIT` |
| `stock.issue.create` | GET | `/stock/issue` | `stock.issue` | `owner`, `admin` | P1 | `CMDK-NAV`, `DOC-SUPPLIER-RETURN`, `HOME-OPS-ACTION`, `ITEM-ISSUE`, `SHELL-NAV-SUB`, `STOCK-ISSUE` |
| `stock.issue.store` | POST | `/stock/issue` | `stock.issue` | `owner`, `admin` | P1 | `ISS-SUBMIT` |
| `stock.documents.index` | GET | `/stock/documents` | `stock.view` | `owner`, `admin` | P1 | `CMDK-NAV`, `DOC-BACK`, `DOCS-FILTER`, `DOCS-MORE`, `HOME-OPS-DOCS`, `SHELL-NAV-SUB`, `STOCK-DOCS` |
| `stock.documents.show` | GET | `/stock/documents/{number}` | `stock.view` | `owner`, `admin` | P1 | `CMDK-RECORD`, `DOC-SOURCE`, `DOCS-OPEN`, `HOME-OPS-DOCS`, `ISS-VIEW-DOC`, `ITEM-DOC`, `RCV-VIEW-DOC` |
| `stock.documents.cancel` | POST | `/stock/documents/{number}/cancel` | `stock.receive_cancel\|approval:stock.receive_cancel` | `owner`, `admin` | P1 | `DOC-CANCEL` |
| `stock.counts.index` | GET | `/stock/counts` | `stock.count` | `owner`, `admin` | P1 | `CMDK-ACTION`, `CMDK-NAV`, `COUNTS-FILTER`, `COUNTS-MORE`, `HOME-OPS-ACTION`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-SUB`, `STOCK-COUNT` |
| `stock.counts.store` | POST | `/stock/counts` | `stock.count` | `owner`, `admin` | P1 | `COUNTS-START`, `ITEM-COUNT` |
| `stock.counts.show` | GET | `/stock/counts/{count}` | `stock.count` | `owner`, `admin` | P1 | `COUNT-RELOAD`, `COUNT-REVIEW`, `COUNTS-OPEN`, `HOME-ATTN-COUNT` |
| `stock.counts.lines.upsert` | PUT | `/stock/counts/{count}/lines` | `stock.count` | `owner`, `admin` | P1 | `COUNT-QTY`, `COUNT-SCAN` |
| `stock.counts.lines.destroy` | DELETE | `/stock/counts/{count}/lines/{line}` | `stock.count` | `owner`, `admin` | P1 | `COUNT-REMOVE` |
| `stock.counts.review` | POST | `/stock/counts/{count}/review` | `stock.count_post` | `owner`, `admin` | P1 | `COUNT-REVIEW` |
| `stock.counts.post` | POST | `/stock/counts/{count}/post` | `stock.count_post` | `owner`, `admin` | P1 | `COUNT-POST` |
| `stock.counts.cancel` | POST | `/stock/counts/{count}/cancel` | `stock.count` | `owner`, `admin` | P1 | `COUNT-CANCEL` |
| `stock.corrections.store` | POST | `/stock/corrections` | `stock.count+stock.count_post` | `owner`, `admin` | P2 | `POS-LINE-CORRECT` |
| `products.index` | GET | `/products` | `products.view` | `owner`, `admin` | P1 | `CMDK-MORE`, `CMDK-NAV`, `HOME-ATTN-UNPRICED`, `HOME-OPS-NOPHOTO`, `PF-BACK`, `PROD-FILTER`, `PROD-MORE`, `PROD-SEARCH`, `PROD-SORT`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-PRODUCTS`, `SHELL-NAV-SUB` |
| `products.create` | GET | `/products/create` | `products.manage` | `owner`, `admin` | P1 | `CMDK-ACTION`, `HOME-OPS-ACTION`, `HOME-SETUP`, `PROD-ADD` |
| `products.store` | POST | `/products` | `products.manage` | `owner`, `admin` | P1 | `PF-SAVE`, `PF-SAVE-NEXT` |
| `products.edit` | GET | `/products/{product}/edit` | `products.manage` | `owner`, `admin` | P1 | `CMDK-RECORD`, `HOME-TOP-PRODUCT`, `ITEM-EDIT`, `PROD-OPEN`, `PROD-SEARCH` |
| `products.update` | PUT | `/products/{product}` | `products.manage` | `owner`, `admin` | P1 | `PF-SAVE` |
| `products.toggle` | POST | `/products/{product}/toggle` | `products.manage` | `owner`, `admin` | P1 | `PF-TOGGLE`, `PROD-TOGGLE` |
| `brand.logo` | GET | `/media/brand/{variant}` | `public` | `public` | P1 | system |
| `products.photo` | GET | `/media/products/{file}` | `auth` | `owner`, `admin`, `cashier` | P1 | system |
| `products.labels` | GET | `/products/{product}/labels` | `products.view` | `owner`, `admin` | P2 | `PROD-LABELS` |
| `products.quick-store` | POST | `/products/quick` | `products.manage\|approval:products.quick_register` | `owner`, `admin`, `cashier` | P2 | `QREG-ATTACH`, `QREG-NEW`, `QREG-PRICE` |
| `products.import.create` | GET | `/products/import` | `products.import` | `owner`, `admin` | P2 | `HOME-SETUP`, `PROD-IMPORT`, `SHELL-NAV-SUB` |
| `products.import.template` | GET | `/products/import/template` | `products.import` | `owner`, `admin` | P2 | `IMP-TEMPLATE` |
| `products.import.preview` | POST | `/products/import/preview` | `products.import` | `owner`, `admin` | P2 | `IMP-PREVIEW` |
| `products.import.store` | POST | `/products/import` | `products.import` | `owner`, `admin` | P2 | `IMP-COMMIT` |
| `categories.index` | GET | `/categories` | `categories.manage` | `owner`, `admin` | P1 | `CMDK-NAV`, `PROD-CATEGORIES`, `SHELL-NAV-SUB` |
| `categories.store` | POST | `/categories` | `categories.manage` | `owner`, `admin` | P1 | `CAT-ADD`, `PF-CATEGORY-NEW` |
| `categories.update` | PUT | `/categories/{category}` | `categories.manage` | `owner`, `admin` | P1 | `CAT-RENAME` |
| `categories.toggle` | POST | `/categories/{category}/toggle` | `categories.manage` | `owner`, `admin` | P1 | `CAT-TOGGLE` |
| `reports.index` | GET | `/reports` | `reports.view` | `owner`, `admin` | P1 | `CMDK-NAV`, `HOME-ATTN-COST`, `HOME-ATTN-VOIDS`, `HOME-KPI-AVG`, `HOME-NET-SALES`, `HOME-PAYMENTS`, `HOME-TOP-MORE`, `RPT-OUTLET`, `RPT-PERIOD`, `RPT-TAB`, `SHELL-BOTTOM-NAV`, `SHELL-NAV-REPORTS`, `SHELL-NAV-SUB` |
| `reports.export` | GET | `/reports/export` | `reports.view` | `owner`, `admin` | P2 | `RPT-EXPORT` |
| `admin.index` | GET | `/admin` | `settings.manage\|users.manage\|audit.view` | `owner` | P1 | `SHELL-BOTTOM-NAV`, `SHELL-NAV-ADMIN` |
| `admin.outlet.edit` | GET | `/admin/outlet` | `settings.manage` | `owner` | P1 | `ADM-OUTLET`, `CMDK-NAV`, `HOME-SETUP`, `SHELL-NAV-SUB` |
| `admin.outlet.update` | PUT | `/admin/outlet` | `settings.manage` | `owner` | P1 | `OUT-SAVE` |
| `admin.payment-methods.index` | GET | `/admin/payment-methods` | `settings.manage` | `owner` | P1 | `ADM-PAY`, `CMDK-NAV`, `SHELL-NAV-SUB` |
| `admin.payment-methods.store` | POST | `/admin/payment-methods` | `settings.manage` | `owner` | P1 | `PM-ADD` |
| `admin.payment-methods.update` | PUT | `/admin/payment-methods/{method}` | `settings.manage` | `owner` | P1 | `PM-EDIT` |
| `admin.payment-methods.toggle` | POST | `/admin/payment-methods/{method}/toggle` | `settings.manage` | `owner` | P1 | `PM-TOGGLE` |
| `admin.units.index` | GET | `/admin/units` | `settings.manage` | `owner` | P1 | `ADM-UNITS`, `CMDK-NAV`, `SHELL-NAV-SUB` |
| `admin.units.store` | POST | `/admin/units` | `settings.manage` | `owner` | P1 | `UNIT-ADD` |
| `admin.units.update` | PUT | `/admin/units/{unit}` | `settings.manage` | `owner` | P1 | `UNIT-EDIT` |
| `admin.users.index` | GET | `/admin/users` | `users.manage` | `owner` | P1 | `ADM-USERS`, `CMDK-NAV`, `HOME-ATTN-NOPIN`, `HOME-SETUP`, `SHELL-NAV-SUB`, `USR-BACK`, `USR-FILTER` |
| `admin.users.create` | GET | `/admin/users/create` | `users.manage` | `owner` | P1 | `CMDK-ACTION`, `USR-ADD` |
| `admin.users.store` | POST | `/admin/users` | `users.manage` | `owner` | P1 | `USR-SAVE` |
| `admin.users.edit` | GET | `/admin/users/{user}/edit` | `users.manage` | `owner` | P1 | `USR-OPEN` |
| `admin.users.update` | PUT | `/admin/users/{user}` | `users.manage` | `owner` | P1 | `USR-SAVE` |
| `admin.users.reset-password` | POST | `/admin/users/{user}/reset-password` | `users.manage` | `owner` | P1 | `USR-RESET` |
| `admin.users.toggle` | POST | `/admin/users/{user}/toggle` | `users.manage` | `owner` | P1 | `USR-TOGGLE` |
| `admin.audit.index` | GET | `/admin/audit` | `audit.view` | `owner` | P1 | `ADM-AUDIT`, `AUD-FILTER`, `AUD-MORE`, `CMDK-NAV`, `SHELL-NAV-SUB` |
| `admin.backup.index` | GET | `/admin/backup` | `backup.manage` | `owner` | P1 | `ADM-BACKUP`, `HOME-ATTN-BACKUP` |
| `admin.backup.store` | POST | `/admin/backup` | `backup.manage` | `owner` | P1 | `BKP-NOW` |
| `admin.backup.link` | POST | `/admin/backup/{run}/link` | `backup.manage` | `owner` | P1 | `BKP-DOWNLOAD`, `BKP-SAVE` |
| `admin.backup.download` | GET | `/admin/backup/{run}/download` | `backup.manage` | `owner` | P1 | `BKP-DOWNLOAD`, `BKP-SAVE` |
| `admin.backup.transfers.store` | POST | `/admin/backup/{run}/transfers` | `backup.manage` | `owner` | P1 | `BKP-CHECK`, `BKP-CONFIRM-EXT`, `BKP-DOWNLOAD`, `BKP-SAVE` |
| `admin.backup.key.edit` | GET | `/admin/backup/key` | `backup.manage` | `owner` | P1 | `BKP-KEY` |
| `admin.backup.key.store` | POST | `/admin/backup/key` | `backup.manage` | `owner` | P1 | `BKP-KEY-SAVE` |
| `admin.backup.uploads.store` | POST | `/admin/backup/uploads` | `backup.manage` | `owner` | P1 | `BKP-UPLOAD` |
| `admin.backup.uploads.chunk` | PUT | `/admin/backup/uploads/{upload}/chunks/{index}` | `backup.manage` | `owner` | P1 | `BKP-UPLOAD` |
| `admin.backup.uploads.complete` | POST | `/admin/backup/uploads/{upload}/complete` | `backup.manage` | `owner` | P1 | `BKP-UPLOAD` |
| `admin.recovery.store` | POST | `/admin/recovery` | `backup.manage` | `owner` | P1 | `RCV-START` |
| `admin.recovery.show` | GET | `/admin/recovery/{request}` | `backup.manage` | `owner` | P1 | system |
| `admin.recovery.confirm` | POST | `/admin/recovery/{request}/confirm` | `backup.manage` | `owner` | P1 | `RCV-CONFIRM`, `RCV-DRILL` |
| `admin.recovery.cancel` | POST | `/admin/recovery/{request}/cancel` | `backup.manage` | `owner` | P1 | `RCV-CANCEL` |
| `recovery.status` | GET | `/pemulihan` | `public` | `public` | P1 | system |
| `pin.edit` | GET | `/settings/pin` | `approvals.give` | `owner`, `admin` | P1 | `SHELL-PIN` |
| `pin.update` | PUT | `/settings/pin` | `approvals.give` | `owner`, `admin` | P1 | `ACC-PIN` |
| `device.test` | GET | `/settings/device` | `auth` | `owner`, `admin`, `cashier` | P1 | `CMDK-NAV`, `HOME-SETUP`, `SHELL-DEVICE` |
| `device.test-receipt` | GET | `/settings/device/test-receipt` | `auth` | `owner`, `admin`, `cashier` | P1 | `DEV-TEST-RECEIPT`, `OUT-TEST-RECEIPT` |

## Cuts (DIPOTONG)

Absent on purpose and listed in `contracts/cuts.json` (docs/08 §5, docs/RELEASE-NOTES.md). A cut route is not registered and a cut action is rendered nowhere; FT-CONTRACT-01 fails when either is built without removing the cut.

- docs/08 §5 item 4: CAP-06 outlet switcher: actions `SHELL-OUTLET-SWITCH`, `RPT-OUTLET`; routes `outlet.switch`. D-02 defaults to one outlet; the switcher and the report filter only appear with several.

## Gaps

### Actions missing in the front end (0)

None.

### Actions without tests (0)

None.

### Test IDs not found in test sources (0)

None.

### Routes without action (0)

None.

### Unknown targets (0)

None.

## Manual device checks

Not gaps: these IDs are the go-live checks on the real counter and storeroom devices (docs/06-TEST-SECURITY.md, gate G-11), recorded in the go-live checklist rather than in a test file.

- `HW-01`
- `HW-02`
- `HW-03`
- `HW-06`
