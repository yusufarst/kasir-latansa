# 05 — Flows: sitemap, critical workflows, failure paths, action groups

Status: planning baseline v1.3 (2026-12-05), owner-approved 2026-12-05. Diagrams visualize rules defined elsewhere: business rules in [01](01-PRODUCT.md), interaction and recovery in [04](04-UI-UX.md), actions and routes in [contracts/actions.json](../contracts/actions.json), access in [contracts/permissions.json](../contracts/permissions.json). Labels are Indonesian where they mirror the UI.

## FLOW-01 Sitemap and role access

Role letters: K Kasir, A Admin Operasional, O Owner. Items a role cannot use are hidden, not disabled. The subgraphs are the navigation groups of [04 §5.1](04-UI-UX.md#51-menu-and-start-page-by-role); phones add the bottom navigation per role.

```mermaid
flowchart LR
  LOGIN["Masuk"] --> LAND{"Halaman awal per peran"}
  LAND -->|Owner, Admin Operasional| HOME["Beranda<br/>O eksekutif, A operasional"]
  LAND -->|Kasir| POS["Kasir<br/>K A O"]
  HOME --> STOCK["Stok<br/>A O"]
  subgraph JUAL["Penjualan"]
    POS --> PAY["Pembayaran"]
    POS --> CASH["Kas masuk atau keluar"]
    POS --> CLOSE["Tutup shift"]
    SALES["Transaksi<br/>K milik sendiri, A O semua"] --> SALE["Detail transaksi"]
    SALE --> RET["Retur"]
    SALES --> SHIFTS["Shift"] --> SHIFT["Detail shift"]
  end
  subgraph STOK["Stok"]
    STOCK --> RCV["Terima barang"]
    STOCK --> ISS["Keluarkan barang"]
    STOCK --> COUNTS["Hitung stok"] --> COUNT["Lembar hitung"]
    STOCK --> CARD["Kartu stok"]
    STOCK --> DOCS["Riwayat dokumen"] --> DOC["Detail dokumen"]
  end
  subgraph KATALOG["Produk<br/>A O"]
    PRODUCTS["Daftar produk"] --> PFORM["Tambah atau ubah produk"]
    PRODUCTS --> CATS["Kategori"]
    PRODUCTS --> IMPORT["Impor"]
  end
  subgraph ADMIN["Pengaturan<br/>O"]
    ADM["Pengaturan"] --> OUTLET["Outlet dan struk"]
    ADM --> PM["Metode pembayaran"]
    ADM --> UNITS["Satuan"]
    ADM --> USERS["Pengguna"] --> UFORM["Tambah atau ubah pengguna"]
    ADM --> AUDIT["Log aktivitas"]
  end
  HOME --> REPORTS["Laporan<br/>A O, laba kotor hanya O"]
  HOME --> PRODUCTS
  HOME --> ADM
  ACCOUNT["Akun: profil, kata sandi, PIN A O,<br/>keamanan A O, perangkat ini"]
```

## FLOW-02 Sign-in and start page

```mermaid
flowchart TD
  A["Buka aplikasi"] --> B["Masuk: username dan kata sandi"]
  B --> C{"Valid dan aktif?"}
  C -->|tidak| D["Username atau kata sandi salah, atau akun nonaktif"] --> B
  C -->|terlalu sering| E["RATE_LIMITED: tunggu"] --> B
  C -->|ya| F{"Verifikasi dua langkah aktif?"}
  F -->|ya| G["Kode atau kode pemulihan"] --> H{"Benar?"}
  H -->|tidak| G
  H -->|ya| I
  F -->|tidak| I{"Wajib ganti kata sandi?"}
  I -->|ya| J["Buat kata sandi baru"] --> K
  I -->|tidak| K{"Peran, start_pages"}
  K -->|Owner| L["Beranda eksekutif"]
  K -->|Admin Operasional| N["Beranda operasional"]
  K -->|Kasir| M["Kasir"]
  P["Lupa kata sandi"] --> Q["Owner membuat kata sandi sementara"] --> B
```

## FLOW-03 Selling: happy path and alternates

```mermaid
flowchart TD
  S0["Kasir dibuka, katalog dimuat"] --> S1{"Shift sendiri OPEN?"}
  S1 -->|tidak| S2["Kartu Buka shift, modal awal terisi"] --> S3["Buka shift"] --> S4
  S1 -->|ya| S4["Scan atau cari produk"]
  S4 -.->|atau| K1["Ketuk kartu produk di katalog<br/>kategori, foto, stok"]
  K1 -->|stok habis dan stok minus diblokir| K2["Kartu nonaktif: Stok habis"] --> S4
  K1 -->|bisa dijual| S6
  S4 --> S5{"Hasil pencocokan"}
  S5 -->|cocok dan bisa dijual| S6["Baris ditambah atau jumlah +1<br/>bunyi, sorot, total"]
  S5 -->|tidak dikenal| U1["Banner dan chip belum terdaftar"]
  U1 -->|Daftarkan| U2["Daftarkan barcode<br/>Kasir perlu PIN penyetuju"] --> S6
  U1 -->|Cari manual atau Tutup| S4
  S5 -->|nonaktif atau tanpa harga| U3["Alasan tampil, Isi harga bila diizinkan"] --> S4
  S6 --> S7{"Berikutnya"}
  S7 -->|scan lagi| S4
  S7 -->|ubah atau hapus baris| S8["Stepper atau hapus dengan Urungkan"] --> S7
  S7 -->|Bayar| P1{"Syarat Bayar terpenuhi?"}
  P1 -->|tidak| P2["Tombol nonaktif dengan alasan"] --> S7
  P1 -->|ya| P3["Pembayaran: metode, uang diterima, kembalian"]
  P3 --> P4["Selesaikan pembayaran"]
  P4 --> P5{"Jawaban server"}
  P5 -->|tercatat| P6["Transaksi selesai, kembalian besar, struk otomatis"]
  P6 -->|scan berikutnya| S4
  P5 -->|PRICE_CHANGED| P7["Baris diperbarui, konfirmasi ke pelanggan"] --> P3
  P5 -->|INSUFFICIENT_STOCK| P8["Baris ditandai, kurangi atau koreksi stok"] --> S7
  P5 -->|tidak pasti| P9["Periksa status dengan client_uuid yang sama"]
  P9 -->|tercatat| P6
  P9 -->|belum tercatat| P3
  P9 -->|server tidak terjangkau| P10["Keranjang terkunci, Periksa lagi"] --> P9
```

## FLOW-04 Scanner input routing

Thresholds and rules: [COMMON-STANDARD §8](../COMMON-STANDARD.md#8-barcode-scanning) and [04 §9.1](04-UI-UX.md#91-scanner-input-kasir-specifics).

```mermaid
flowchart TD
  K["keydown pada fase capture"] --> B{"Burst scanner?<br/>minimal 4 karakter, jeda maksimal ambang"}
  B -->|tidak| T["Ketikan biasa"]
  T --> T1{"Enter di kolom scan?"}
  T1 -->|ya| N["Normalisasi kode"]
  T1 -->|tidak| T2["Hasil pencarian setelah jeda 300 ms"]
  B -->|ya| F{"Fokus saat ini"}
  F -->|kolom scan| N
  F -->|kolom lain di dialog| D["Nilai dikembalikan, akhiran ditahan,<br/>pesan Scan diabaikan"]
  F -->|di luar input| R["Buffer dialihkan ke kolom scan layar"] --> N
  F -->|panel Transaksi selesai| NS["Transaksi baru dimulai"] --> N
  N --> DUP{"Kode sama di bawah 250 ms?"}
  DUP -->|ya| X["Diabaikan sebagai double read"]
  DUP -->|tidak| L1{"Barcode persis di katalog?"}
  L1 -->|ya| OK["Hasil per layar"]
  L1 -->|tidak| L2{"Kode produk persis?"}
  L2 -->|ya| OK
  L2 -->|tidak| L3{"catalog.lookup di server"}
  L3 -->|ketemu| OK
  L3 -->|tidak ketemu| UNK["Tidak dikenal, atau nomor struk"]
  L3 -->|offline| OFF["Tidak bisa memeriksa, cek koneksi"]
```

## FLOW-05 Checkout transaction (idempotent)

Data rules: [03-DATABASE.md](03-DATABASE.md). Recovery UX: RC-01, RC-08 in [04 §9.5](04-UI-UX.md#95-recovery).

```mermaid
sequenceDiagram
  autonumber
  participant K as Browser Kasir
  participant S as Laravel
  participant D as PostgreSQL
  K->>K: Selesaikan pembayaran, client_uuid dibuat, tombol dikunci
  K->>S: POST pos.checkout dengan uuid, baris, harga harapan, pembayaran, token diskon
  S->>S: Izin, shift OPEN, aturan pembayaran BR-07
  S->>D: BEGIN dengan lock_timeout dan statement_timeout
  S->>D: Cari penjualan dengan client_uuid ini
  alt sudah ada dengan payload sama
    S-->>K: 200 hasil transaksi yang sama
  else sudah ada dengan payload berbeda
    S-->>K: 409 IDEMPOTENCY_CONFLICT
  else baru
    S->>D: Kunci saldo stok FOR UPDATE urut product_id
    S->>S: Bandingkan harga dan stok BR-14 BR-20
    alt harga berubah atau stok kurang
      S->>D: ROLLBACK
      S-->>K: 409 PRICE_CHANGED atau INSUFFICIENT_STOCK
    else valid
      S->>D: Nomor dokumen, penjualan, baris, pembayaran, pergerakan stok, saldo, audit
      S->>D: COMMIT, unik client_uuid menolak duplikat paralel
      S-->>K: 201 nomor, kembalian, versi katalog
    end
  end
  opt jaringan putus, timeout atau 5xx
    K->>S: GET pos.checkout.status dengan uuid yang sama
    S-->>K: tercatat dengan hasil, atau belum tercatat
  end
```

## FLOW-06 Shift lifecycle

```mermaid
stateDiagram-v2
  [*] --> OPEN: Buka shift dengan modal awal
  OPEN --> OPEN: Jual, kas masuk atau keluar, retur, batal
  OPEN --> COUNTED: Lanjut, hitung buta
  COUNTED --> COUNTED: Hitung ulang, hitungan pertama tetap disimpan
  COUNTED --> OPEN: Kembali berjualan
  COUNTED --> CLOSED: Tutup shift, catatan wajib bila ada selisih
  CLOSED --> [*]
  note right of COUNTED
    Penjualan dan kas diblokir.
    Admin Operasional atau Owner dapat menutup shift orang lain (R4).
  end note
```

## FLOW-07 On-the-spot approval

```mermaid
sequenceDiagram
  autonumber
  participant R as Peminta di perangkatnya
  participant U as Dialog persetujuan
  participant S as Laravel
  R->>S: Aksi tanpa izin langsung, misalnya batalkan transaksi
  S-->>R: 403 APPROVAL_REQUIRED
  R->>U: Dialog berisi penyetuju yang memenuhi R5
  U->>U: Penyetuju memilih nama dan mengetik PIN 6 digit
  U->>S: POST approvals dengan aksi, nilai terikat, penyetuju, PIN
  alt PIN benar dan R5 terpenuhi
    S-->>U: Token sekali pakai, berlaku 300 detik
    U->>S: Aksi diulang dengan token dan client_uuid yang sama
    S-->>R: Berhasil, audit mencatat peminta dan penyetuju
  else PIN salah
    S-->>U: PIN_INVALID dengan sisa percobaan
  else lima kali salah
    S-->>U: PIN_LOCKED 15 menit, pilih penyetuju lain
  end
```

## FLOW-08 Void and return

```mermaid
flowchart TD
  A["Scan struk atau ketik nomor"] --> B["Detail transaksi"]
  B --> C{"Status Selesai?"}
  C -->|Dibatalkan| C1["Hanya dilihat"]
  C -->|ya| D{"Pilihan"}
  D -->|Cetak ulang| E["Struk bertanda SALINAN"]
  D -->|Batalkan transaksi| F{"Shift transaksi OPEN dan belum ada retur?"}
  F -->|tidak| F1["Catatan: gunakan Retur"]
  F -->|ya| F2["Alasan dan konfirmasi"] --> F3{"Punya sales.void?"}
  F3 -->|tidak| F4["Persetujuan PIN"] --> F5
  F3 -->|ya| F5["Pembayaran dibalik ke shift asal,<br/>stok kembali, status Dibatalkan"]
  D -->|Retur| G{"Punya shift OPEN?"}
  G -->|tidak| G1["Buka shift dulu"]
  G -->|ya| H["Jumlah per baris, alasan,<br/>kembali ke stok, metode pengembalian"]
  H --> I{"Punya sales.return?"}
  I -->|tidak| I1["Persetujuan PIN"] --> J
  I -->|ya| J["Dokumen retur, uang keluar dari shift sekarang,<br/>stok kembali bila dipilih"]
  J --> K["Cetak struk retur"]
```

## FLOW-09 Receiving and issuing

```mermaid
flowchart TD
  A["Stok"] --> B{"Pekerjaan"}
  B -->|Terima barang| R1["Draf perangkat dipulihkan bila ada"]
  R1 --> R2["Scan barang"]
  R2 --> R3{"Dikenal?"}
  R3 -->|tidak| R4["Daftarkan, harga jual boleh kosong, R6"] --> R5
  R3 -->|ya| R5["Baris: jumlah, satuan atau kemasan, harga beli"]
  R5 -->|barang berikutnya| R2
  R5 --> R6["Simpan penerimaan"]
  R6 --> R7{"Jawaban server"}
  R7 -->|berhasil| R8["Dokumen TB, stok dan nilai bertambah"]
  R7 -->|validasi| R5
  R7 -->|tidak pasti| R9["Ulangi dengan client_uuid yang sama"] --> R7
  B -->|Keluarkan barang| I1["Pilih alasan"] --> I2["Scan barang dan jumlah"]
  I2 --> I3["Simpan pengeluaran"]
  I3 --> I4{"Stok cukup atau minus diizinkan?"}
  I4 -->|ya| I5["Dokumen BK, stok berkurang dengan HPP rata-rata"]
  I4 -->|tidak| I6["INSUFFICIENT_STOCK, stok tersedia ditampilkan"] --> I2
```

## FLOW-10 Stock count while the shop keeps selling

Example (BR-16): system 10, counted 9, then 2 sold (balance 8); posting applies 9 − 10 = −1, result 7.

```mermaid
flowchart TD
  A["Hitung stok"] --> B["Mulai hitung, dokumen SO berstatus Draf"]
  B --> C["Scan dan isi jumlah dihitung, sistem disembunyikan"]
  C --> D["Disimpan per baris: dihitung dan stok sistem saat itu"]
  D --> C
  C --> E["Tinjau selisih"]
  C --> X["Batalkan hitungan"] --> Y["Dibatalkan, stok tidak berubah"]
  E --> H["Posting: delta sama dengan dihitung dikurangi sistem saat dihitung"]
  H --> I{"Saldo jadi negatif dan outlet memblokir?"}
  I -->|ya| J["INSUFFICIENT_STOCK pada baris"] --> C
  I -->|tidak| K["Diposting, produk yang tidak dihitung tetap"]
```

## FLOW-11 Product and barcode lifecycle

```mermaid
flowchart TD
  A["Barcode tidak dikenal atau produk tanpa harga"] --> B{"Layar"}
  B -->|Kasir| C{"Punya products.manage dan products.price?"}
  C -->|tidak| D["Persetujuan PIN products.quick_register"] --> E
  C -->|ya| E["Produk baru dengan jumlah di toko sekarang<br/>sebagai hitung awal (BR-32), tambah ke produk lain,<br/>atau isi harga"]
  E --> G["Barang masuk keranjang"]
  B -->|Terima atau Hitung| F["Daftarkan, harga jual boleh kosong, R6"]
  F -->|dengan harga| L
  F -->|tanpa harga| H["Produk belum ada harga jual, belum bisa dijual"]
  H --> I["Beranda: antrean kerja dan perlu perhatian"] --> J["Admin Operasional atau Owner mengisi harga"]
  J --> L["Bisa dijual"]
  M["Admin Operasional atau Owner: Tambah produk atau Impor CSV/Excel"] --> L
  L --> N["Nonaktifkan bila tidak dijual lagi, data lama tetap"]
  R["Ubah produk, aktif atau nonaktif"] --> P1["Ambil foto (HP dan tablet),<br/>Pilih foto atau Ganti foto"]
  P1 --> P2{"JPG, PNG atau WebP?"}
  P2 -->|tidak| P3["Pesan di kolom foto"] --> P1
  P2 -->|ya| P4["Dikecilkan di browser ke maks 2400 px,<br/>pratinjau Baru, bisa Batalkan foto baru"]
  P4 --> P5["Simpan: server cek isi, 10 MB dan 24 MP,<br/>putar sesuai EXIF, hapus metadata,<br/>WebP 1600, 640 dan 320 px"]
  P5 --> P6["photo_sha256 diganti, audit product.photo_set"]
  R --> Q1["Hapus foto, Urungkan sampai Simpan"] --> Q2["Rujukan dikosongkan, audit product.photo_removed"]
  P6 --> P7["Berkas tanpa rujukan dihapus app:prune setelah 24 jam"]
  Q2 --> P7
```

## FLOW-12 Stock, cost and report lineage

```mermaid
flowchart LR
  RCV["Terima barang: jumlah dan nilai"] --> MOV["Pergerakan stok, tidak bisa diubah"]
  ISS["Keluarkan barang"] --> MOV
  CNT["Posting hitung"] --> MOV
  SALE["Penjualan: snapshot harga dan HPP"] --> MOV
  RET["Retur: porsi HPP bila kembali ke stok"] --> MOV
  VOID["Batal: HPP baris kembali"] --> MOV
  MOV --> BAL["Saldo stok: jumlah dan nilai total"]
  BAL --> RSTK["Laporan stok dan nilai stok"]
  SALE --> RSALE["Laporan penjualan BR-30"]
  RET --> RSALE
  VOID -.->|dikecualikan| RSALE
  SALE --> RPROF["Laba kotor bila KASIR_COSTING=on"]
  RET --> RPROF
  INT["kasir:integrity, saldo sama dengan jumlah pergerakan"] -.-> BAL
```

## FLOW-13 Beranda period, comparison and drilldown (VS16-B)

The data contract is [DASHBOARD-DATA-CONTRACTS.md](DASHBOARD-DATA-CONTRACTS.md); the server resolves the range and every figure.

```mermaid
flowchart LR
  REQ["Beranda ?period atau ?from&to"] --> RES{"Rentang valid?<br/>tanggal WIB, inklusif, maks. 366 hari"}
  RES -->|tidak| TODAY["Hari ini + alasan di range.error"]
  RES -->|ya| RNG["Rentang + pembanding sepanjang sama"]
  TODAY --> RNG
  RNG --> GR{"Panjang rentang"}
  GR -->|1 hari| H["Tren per jam"]
  GR -->|"sampai 92 hari"| D["Tren per hari"]
  GR -->|"lebih dari 92 hari"| M["Tren per bulan"]
  RNG --> KPI["KPI BR-30: kotor, diskon, retur, bersih,<br/>transaksi, rata-rata, selisih kas"]
  RNG --> MIX["Per metode, per kategori, produk terlaris"]
  KPI --> RPT["Laporan dengan rentang yang sama"]
  MIX --> RPT
  STK["Kesehatan stok: menipis, habis, minus"] --> LST["Daftar Stok dengan filternya"]
```

## Failure and recovery map

| Failure | Detected by | User sees (04 §9.5) | Data guarantee ([03](03-DATABASE.md)) | Test |
|---|---|---|---|---|
| Network drop or timeout during a commit | fetch error, 20 s timeout | RC-01 status check, form locked | One transaction per commit; unique `client_uuid` | E2E-POS-04, FT-SALE-02 |
| Double click or repeated Enter | in-flight lock | Button disabled "Memproses…" | Same `client_uuid`, unique constraint | E2E-POS-04 |
| Scanner suffix in a dialog | burst classifier | IS-15 message, value restored | Nothing sent | E2E-POS-02 |
| Price changed after the cart was built | server comparison | RC-08 lines updated | Sale uses current price only after confirmation | FT-SALE-02 |
| Two cashiers sell the last unit | row lock on the balance | INSUFFICIENT_STOCK on the second | Locks in product order; no negative balance when blocked | FT-SALE-02 |
| Session expired | 401/419 | RC-03 sign in, draft restored | No partial writes | E2E-AUTH-01 |
| Browser closed or reloaded | page load | RC-04 cart restored, pending checkout re-checked | Pending UUID resolved before edits | E2E-POS-04 |
| Printer out of paper | cashier | RC-05 Cetak ulang | Print is read-only | HW-03 |
| Wrong or locked PIN | server | RC-06 attempts left, another approver | Lock 15 min; audit | FT-APPR-01 |
| Deploy in progress or server error | 503/500 | RC-07 retry, reference code | Rolling update; migrations before traffic ([07](07-DEPLOYMENT.md)) | FT-OPS-01 |
| Count posted while sales continue | snapshot per line | Review shows effect on current balance | Delta from system-at-count (BR-16) | FT-INV-02 |
| Ledger and balance disagree | `kasir:integrity` | Admin alert in deploy log | Movements immutable; balance recomputable | FT-OPS-01 |

## Action groups

Related actions are tested together; each action's own test IDs are in [actions.json](../contracts/actions.json).

| Group | Actions | Scenario tests |
|---|---|---|
| Navigation and roles | SHELL-NAV-\*, SHELL-BOTTOM-NAV, SHELL-ACCOUNT-MENU, SHELL-PROFILE, SHELL-MENU-SHEET, SHELL-SIDEBAR, SHELL-SKIP, ERR-\* | E2E-ROLE-01, E2E-UI-01, FT-ACL-01 |
| Pencarian Cepat | CMDK-\* | E2E-CMDK-01, FT-SEARCH-01 |
| Sign-in and account | LOGIN-SUBMIT, TFA-SUBMIT, PWD-REQ-\*, ACC-\*, SHELL-LOGOUT | FT-AUTH-01, FT-AUTH-02, FT-AUTH-03, E2E-AUTH-01 |
| Shift and cash | POS-OPEN-SHIFT, POS-STALE-\*, SHELL-SHIFT-\*, SHELL-CASH-\*, CASH-\*, CLOSE-\*, SHIFT-\*, SHIFTS-\* | FT-SHIFT-01, FT-SHIFT-02, E2E-SHIFT-01 |
| Selling | POS-\*, PAY-\*, DISC-\*, SHELL-KEY-\* | FT-SALE-01, FT-SALE-02, E2E-POS-01, E2E-POS-03, E2E-POS-04, E2E-POS-06 |
| Scanner | SHELL-HID-SCAN, POS-SCAN, POS-MULTIPLIER, RCV-SCAN, ISS-SCAN, COUNT-SCAN, STOCK-SEARCH, PROD-SEARCH, SALES-LOOKUP, PF-BARCODE-ADD, DEV-SCAN-TEST | E2E-POS-02, HW-01, HW-02 |
| Approvals | APPR-\*, ACC-PIN, SHELL-PIN, every `approval:` action | FT-APPR-01, E2E-POS-03 |
| After the sale | SALES-\*, SALE-\*, RET-\* | FT-SALE-03, FT-RET-01, FT-RET-02, E2E-SALES-01 |
| Receiving and issuing | STOCK-\*, ITEM-\*, RCV-\*, ISS-\*, DOCS-\*, DOC-\* | FT-INV-01, E2E-INV-01 |
| Counting | COUNTS-\*, COUNT-\*, ITEM-COUNT, POS-LINE-CORRECT | FT-INV-02, E2E-INV-02 |
| Catalog | PROD-\*, PF-\*, CAT-\*, QREG-\*, IMP-\*, POS-UNKNOWN-\* | FT-PROD-01, FT-PROD-02, FT-PHOTO-01, FT-LIST-01, FT-IMPORT-01, E2E-PROD-01, E2E-POS-05 |
| Home and reports | HOME-\*, RPT-\* | FT-RPT-01, FT-RPT-02, E2E-RPT-01 |
| Administration | ADM-\*, OUT-\*, PM-\*, UNIT-\*, USR-\*, AUD-\* | FT-ADMIN-01, FT-AUDIT-01, E2E-ADMIN-01 |
| Device and printing | DEV-\*, PRINT-MANUAL, POS-PRINT, POS-REPRINT, SALE-REPRINT, CLOSE-PRINT, SHIFT-PRINT, OUT-TEST-RECEIPT | E2E-DEVICE-01, HW-01 to HW-06 |
| Contract integrity | all routes, `forbidden_routes` | FT-CONTRACT-01, FT-ACL-01 |
