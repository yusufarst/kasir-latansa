# STATUS — Kasir Latansa

Laporan status operasional untuk pemilik dan untuk review kedua (ChatGPT) melalui GitHub. Catatan teknis lengkap tetap di [08-EXECUTION.md §8](08-EXECUTION.md#8-progress-log). Status terbaru selalu di atas.

**Terakhir diperbarui:** 2026-12-06 00:16 WIB

## 1. Ringkasan

| Butir | Status |
|---|---|
| Status eksekusi | **SEDANG DIKERJAKAN** |
| Slice | 14 total (VS0–VS13) |
| Merged ke `main` dan CI hijau | 9: VS0–VS8 |
| Selesai di lokal, belum merged | VS9 (dalam PR ini), VS10, VS11 |
| Belum dikerjakan | VS12 (P2 menurut nilai), VS13 (hardening dan go-live) |
| Progres aktual | **64%** (9/14 merged dan terverifikasi CI). Terverifikasi di production: **0%** |
| Tugas sekarang | VS9: Beranda dan Laporan, ditambah perbaikan scanner KSR-01 |
| Tugas berikutnya | VS10 (pengaturan, perangkat), lalu VS11 (pipeline rilis) |
| Biaya tambahan | Rp0 |
| Kesiapan production | Belum. Menunggu VS11, otorisasi rilis pemilik (D-08), dan VS13 |

Arti tingkatan: *lokal* = dikerjakan dan diuji di sesi cloud; *pushed* = ada di branch GitHub; *merged* = masuk `main` lewat PR dengan gate `gate` hijau; *production* = terverifikasi di server.

## 2. Slice

| Slice | Status | PR | Catatan |
|---|---|---|---|
| VS0–VS5 | Merged, CI hijau | [#1](https://github.com/yusufarst/kasir-latansa/pull/1)–[#6](https://github.com/yusufarst/kasir-latansa/pull/6) | Fondasi, akses, katalog, penjualan pertama, stok masuk, persetujuan PIN |
| VS6 | Merged, CI hijau | [#7](https://github.com/yusufarst/kasir-latansa/pull/7) | Kas shift, hitung buta, tutup shift |
| VS7 | Merged, CI hijau | [#8](https://github.com/yusufarst/kasir-latansa/pull/8) | Batal transaksi, retur, daftar penjualan, dialog persetujuan |
| VS8 | Merged, CI hijau | [#9](https://github.com/yusufarst/kasir-latansa/pull/9) | Keluarkan barang, hitung stok |
| VS9 | Pushed, PR dibuka | [#10](https://github.com/yusufarst/kasir-latansa/pull/10) | Beranda Owner dan Admin, Laporan; perbaikan KSR-01 dan KSR-03 |
| VS10 | Lokal | – | Outlet dan struk, metode bayar, satuan, log aktivitas, perangkat ini |
| VS11 | Lokal | – | Image rilis, smoke image, workflow rilis dan smoke, `kasir:numbering-floor`, backup file |
| VS12 | Belum | – | P2 menurut nilai (dipotong dari belakang bila waktu habis) |
| VS13 | Belum | – | Regresi penuh, gate G-01…G-12, go-live |

**Bukti uji lokal terakhir** (ujung tumpukan VS7…VS11, sebelum VS8 di-merge): Pest 334 lulus, Vitest lulus, lint, tipe, dan build bersih, Playwright 100/100 (phone + desktop) di Chromium 1255, versi yang sama dengan CI. Untuk VS8 setelah perbaikan KSR-01: Playwright 70/70. Branch VS9 (dengan perbaikan KSR-01 dan KSR-03): Pest 288, Vitest 171, Playwright 84/84.

## 3. Isu

| ID | Tingkat | Status | Fungsi | Ringkasan |
|---|---|---|---|---|
| KSR-01 | Tinggi | VERIFYING | Scan HID (Kasir, Stok, Penjualan) | Karakter pertama scan kadang hilang |
| KSR-02 | Sedang | OPEN (dipantau) | E2E-SHIFT-01 di phone | Menu chip shift tertutup sendiri di CI |
| KSR-03 | Tinggi | VERIFYING | Beranda dan Laporan | Kas seharusnya shift sendiri terlihat sebelum hitung buta (BR-09) |
| KSR-04 | Sedang | VERIFYING | E2E-OPS-01, E2E-RPT-01 | CI PR #10 merah: uji Beranda membaca halaman sebelum kembali dari `goBack` |

### KSR-01 — Karakter awal scan hilang

- **Gejala dan bukti:**
  - E2E-INV-01 sesekali mencari `q=991234500031`, padahal yang di-scan `8991234500031`.
  - Sekali muncul flake E2E-POS-02 di phone.
  - Reproduksi dengan probe Playwright di halaman Stok, CPU diperlambat 4×: 7 dari 15 scan kehilangan 1 sampai 6 karakter awal.
- **Akar masalah (terkonfirmasi dengan pengukuran):**
  1. **Aplikasi.** Listener scanner mengukur jeda antar-tombol dengan waktu saat handler berjalan (`performance.now()`). Saat main thread sibuk, tombol yang mengantre diproses berdempet, jeda tampak lebih dari 35 ms, dan run dimulai ulang di tengah burst.
  2. **Alat uji.** `page.keyboard.type` di Playwright baru mengirim tombol berikutnya setelah halaman selesai memproses tombol sebelumnya. Saat halaman sibuk, jeda nyata antar-tombol jadi 35–43 ms (terukur lewat `event.timeStamp`), sedangkan scanner sungguhan tidak menunggu.
- **Yang sudah dicoba:**
  - `useLayoutEffect` untuk memasang listener: tidak cukup, 9/15 masih hilang.
  - `event.timeStamp`: kehilangan multi-karakter hilang, tetapi karakter pertama masih hilang (10/15). Sisa ini berasal dari alat uji.
- **Solusi (di PR VS9):**
  - Aplikasi memakai `event.timeStamp` dan memasang listener di layout effect.
  - Helper E2E `hidScan` mengirim seluruh burst lewat DevTools protocol tanpa menunggu tiap tombol, seperti scanner HID.
- **Verifikasi:**
  - Probe dengan helper baru di CPU 4× dan 8×: 0/15 hilang, baik di kode lama maupun baru.
  - E2E VS8 lengkap: 70/70.
  - **Belum SOLVED** sampai CI PR VS9 hijau dan di-merge.
- **Pemilik / review kedua:** perlu review kedua (lihat §6). Tidak ada tindakan pemilik.
- **Catatan untuk Latansa Jogja:** detektor scan yang sama berlaku di sana (COMMON-STANDARD §8). Temuan ini dibagikan ke sesi Latansa Jogja.

### KSR-02 — Menu chip shift tertutup sendiri (phone, CI)

- **Gejala dan bukti:** dua run CI PR #7 gagal di E2E-SHIFT-01 phone. Menu chip sempat terbuka, lalu elemennya terlepas dari DOM. Snapshot akhir: tombol chip fokus, menu tidak terbuka.
- **Akar masalah:** **belum diketahui.** Dugaan: interaksi waktu antara penutupan menu sebelumnya, atau pemulihan fokus Radix, dengan navigasi Inertia. Masalah ini tidak tereproduksi di lokal: Chromium 1243 dan 1255, CPU diperlambat sampai 30×, uji penuh.
- **Yang sudah dicoba:**
  - Menunggu heading halaman tujuan sebelum klik chip: tidak cukup.
  - Langkah diagnostik di CI.
- **Mitigasi saat ini:** uji membuka ulang menu bila tertutup, dan setiap pembukaan ulang dicatat (annotation dan log `chip menu closed by itself`). Run yang di-merge tidak perlu membuka ulang sama sekali.
- **Langkah berikutnya:** pantau log CI. Bila muncul lagi, rekam urutan event fokus di CI untuk mencari akar masalah. Dampak ke pengguna belum terbukti.
- **Pemilik / review kedua:** perlu review kedua. Mitigasi di uji tidak boleh dianggap solusi.

### KSR-03 — Hitung kas buta bocor di Beranda dan Laporan

- **Gejala:** Beranda (shift berjalan) dan tab Kasir & shift menampilkan "kas seharusnya" untuk shift OPEN milik orang yang melihatnya, padahal hitung kas bersifat buta (BR-09).
- **Akar masalah (terkonfirmasi):** `Dashboard::openShifts` dan `ReportController::shifts` selalu mengirim `expectedCash`.
- **Solusi:** nilai itu `null` untuk shift OPEN milik pemirsa sendiri. Uji Pest baru: Owner tetap melihat angka shift orang lain, Admin tidak melihat angka shift miliknya sendiri.
- **Verifikasi:** Pest lokal lulus. Menunggu CI PR VS9.

### KSR-04 — Uji Beranda membaca halaman terlalu cepat (CI PR #10)

- **Gejala dan bukti:** run pertama CI PR #10 merah. E2E-OPS-01 desktop mengharapkan "Tidak ada shift berjalan.", padahal Beranda menampilkan satu shift berjalan (Shift 5, kasir demo).
- **Akar masalah (terkonfirmasi dari alur uji):** setelah `page.goBack()`, uji langsung memanggil `locator.count()`, yang tidak menunggu. Halaman yang ditinggalkan belum diganti Beranda, hitungannya 0, dan uji mengambil cabang yang salah. Aplikasi menampilkan data yang benar.
- **Temuan terkait:** E2E-RPT-01 mengandalkan "kemarin pasti kosong". Bila satu run melewati tengah malam WIB, penjualan dari awal run menjadi milik "kemarin". Ini terjadi di lokal pukul 00:00.
- **Solusi:**
  - Uji menunggu Beranda tampil sebelum menghitung baris, di empat tempat.
  - Keadaan kosong diuji pada periode sebelum data demo ada (Januari 2025).
- **Verifikasi:** Playwright lokal 84/84. Menunggu CI PR #10.
- **Pemilik / review kedua:** tidak perlu.

## 4. Tindakan pemilik

1. **Tidak ada untuk saat ini.**
2. Setelah VS11 di-merge dan image pertama terkirim: set package GHCR `kasir-latansa` menjadi **Public** (docs/07 G3).
3. D-09 (tujuan backup off-server) masih "none". Sebelum go-live, `app:backup-files` hanya memberi peringatan, dan backup harian lokal ditambah unduhan mingguan pemilik menjadi satu-satunya cadangan.
4. Rilis production hanya dengan otorisasi pemilik (D-08). PR rilis dari `release/next` tidak akan di-merge oleh agent.

## 5. Rilis

Belum ada. Pipeline rilis (VS11) sudah diuji di lokal: build image, smoke dengan PostgreSQL 18, dan E2E-POS-01 terhadap image. Digest image, rollback, dan bukti backup akan dicantumkan di sini saat PR rilis pertama dibuat.

## 6. Pertanyaan untuk review kedua

1. **KSR-01:** apakah pendekatan `event.timeStamp` cukup aman untuk scanner HID di Chrome Android? Apakah ada risiko `timeStamp` tidak monoton? Dan apakah uji E2E sebaiknya tetap punya satu kasus scan lewat `keyboard.type` biasa?
2. **KSR-02:** dengan Radix DropdownMenu (modal) dan layout Inertia yang persisten, apa penyebab yang masuk akal untuk menu yang tertutup segera setelah dibuka, khusus di runner CI?
3. **KSR-03:** apakah menyembunyikan kas seharusnya hanya untuk shift OPEN milik pemirsa sendiri sudah sesuai BR-09, atau shift kasir lain juga perlu disembunyikan bagi peran tertentu?

## 7. Riwayat isu yang selesai

| ID | Selesai | Ringkasan | Bukti |
|---|---|---|---|
| KSR-00 | VS8 ([#9](https://github.com/yusufarst/kasir-latansa/pull/9)) | Uji balapan `IssueCountRaceTest` bergantung pada urutan hasil `countBy` | CI PR #9 hijau |
