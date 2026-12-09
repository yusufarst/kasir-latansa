# STATUS — Kasir Latansa

Laporan status operasional untuk pemilik dan untuk review kedua (ChatGPT) melalui GitHub. Catatan teknis lengkap tetap di [08-EXECUTION.md §8](08-EXECUTION.md#8-progress-log). Status terbaru selalu di atas.

**Terakhir diperbarui:** 2026-12-10 03:00 WIB

## 1. Ringkasan

| Butir | Status |
|---|---|
| Status eksekusi | **SEDANG DIKERJAKAN** |
| Slice | 15 total (VS0–VS14). VS12 baru: perlindungan data production, backup dan pemulihan, wajib sebelum rilis pertama |
| Merged ke `main` dan CI hijau | 14: VS0–VS13 |
| Dikerjakan, belum merged | VS14 (dalam PR ini) |
| Belum dikerjakan | – (setelah VS14: setup server, rilis pertama dan go-live, semuanya atas otorisasi pemilik) |
| Progres aktual | **93%** (14/15 merged dan terverifikasi CI). Terverifikasi di production: **0%** |
| Tugas sekarang | VS14: review visual akhir per peran, gate G-01…G-12, catatan rilis, dokumen setup server dan worker ops |
| Tugas berikutnya | Setelah PR ini merged: MENUNGGU OTORISASI DEPLOYMENT (tindakan pemilik §7) |
| Biaya tambahan | Rp0 |
| Kesiapan production | Belum. Syarat: uji penerimaan VS12, review visual akhir (VS14), otorisasi rilis pemilik (D-08) |

Arti tingkatan: *lokal* = dikerjakan dan diuji di sesi cloud; *pushed* = ada di branch GitHub; *merged* = masuk `main` lewat PR dengan gate `gate` hijau; *production* = terverifikasi di server.

## 2. Slice

| Slice | Status | PR | Catatan |
|---|---|---|---|
| VS0–VS5 | Merged, CI hijau | [#1](https://github.com/yusufarst/kasir-latansa/pull/1)–[#6](https://github.com/yusufarst/kasir-latansa/pull/6) | Fondasi, akses, katalog, penjualan pertama, stok masuk, persetujuan PIN |
| VS6 | Merged, CI hijau | [#7](https://github.com/yusufarst/kasir-latansa/pull/7) | Kas shift, hitung buta, tutup shift |
| VS7 | Merged, CI hijau | [#8](https://github.com/yusufarst/kasir-latansa/pull/8) | Batal transaksi, retur, daftar penjualan, dialog persetujuan |
| VS8 | Merged, CI hijau | [#9](https://github.com/yusufarst/kasir-latansa/pull/9) | Keluarkan barang, hitung stok |
| VS9 | Merged, CI hijau | [#10](https://github.com/yusufarst/kasir-latansa/pull/10) | Beranda Owner dan Admin, Laporan; perbaikan KSR-01, KSR-03, KSR-04 |
| VS10 | Merged, CI hijau | [#11](https://github.com/yusufarst/kasir-latansa/pull/11) | Outlet dan struk, metode bayar, satuan, log aktivitas, perangkat ini, pencarian Penjualan dan Dokumen stok |
| VS11 | Merged, CI hijau | [#12](https://github.com/yusufarst/kasir-latansa/pull/12) | Image rilis (start-up tanpa migrasi), smoke image, workflow rilis dan smoke, `kasir:numbering-floor` |
| VS12 | Merged, CI hijau | [#13](https://github.com/yusufarst/kasir-latansa/pull/13) | Perlindungan data, backup dan pemulihan; lihat §4 |
| VS13 | Merged, CI hijau | [#14](https://github.com/yusufarst/kasir-latansa/pull/14) | Semua P2 dibangun kecuali pengganti outlet (CAP-06) dan filter outlet laporan: dipotong sesuai default D-02 (satu outlet) |
| VS14 | PR ini | – | Review visual akhir, gate G-01…G-12, catatan rilis (`docs/RELEASE-NOTES.md`), setup server dan worker ops (docs/07), PR rilis memaku image worker dan mencantumkan hash migrasi |

## 3. Isu

| ID | Tingkat | Status | Fungsi | Ringkasan |
|---|---|---|---|---|
| KSR-02 | Sedang | OPEN (dipantau) | E2E-SHIFT-01 di phone | Menu chip shift tertutup sendiri di CI |
| KSR-05 | Sedang | FIXED (#14) | HPP dan laba kotor | Stok yang masuk hanya lewat hitung stok (termasuk stok awal registrasi cepat), tanpa harga beli, terjual dengan HPP 0 tanpa tanda "HPP belum lengkap". Sekarang ditandai (cost_missing), sehingga laba kotor tidak terlalu tinggi dan muncul di perhatian Beranda |

### KSR-02 — Menu chip shift tertutup sendiri (phone, CI)

- **Gejala dan bukti:** dua run CI PR #7 gagal di E2E-SHIFT-01 phone. Menu chip sempat terbuka, lalu elemennya terlepas dari DOM.
- **Akar masalah:** **belum diketahui.** Dugaan: waktu penutupan menu sebelumnya atau pemulihan fokus Radix bersinggungan dengan navigasi Inertia. Tidak tereproduksi di lokal (Chromium 1243 dan 1255, CPU diperlambat sampai 30×).
- **Mitigasi:** uji membuka ulang menu dan mencatat setiap pembukaan ulang. Run CI PR #8, #9 dan #10 hijau.
- **Langkah berikutnya:** pantau log CI; bila muncul lagi, rekam urutan event fokus di CI. Dicek ulang di review visual akhir (VS14) pada ukuran phone.
- **Pemilik / review kedua:** perlu review kedua. Mitigasi di uji bukan solusi.

## 4. Perlindungan data production, backup dan pemulihan (VS12)

Rancangan: `docs/09-DATA-PROTECTION.md`. Aturan permanen: AGENTS.md dan COMMON-STANDARD 1.5.0 §12.10.

| Butir | Status |
|---|---|
| Akses agent ke database production | Tidak ada. Tidak ada kredensial production di sesi, repo, CI atau prompt |
| Identitas database terpisah (owner, migrator, app, ops, recovery) | Selesai (merged #13), FT-DB-01 lulus |
| Penjagaan perintah destruktif berbasis identitas database, bukan hanya `APP_ENV` | Selesai (merged #13), FT-DB-02 lulus; `kasir:migrate` mensyaratkan backup terverifikasi < 60 menit |
| Migrasi saat container start | Dimatikan di VS11; `/up` menjawab 503 sampai skema terkini; migrasi hanya lewat `kasir:migrate` dengan otorisasi pemilik dan backup terverifikasi. Smoke image memeriksa data dan berkas tetap utuh setelah container dibuat ulang (FT-DEPLOY-01) |
| Format paket backup terenkripsi | Selesai (merged #13), 25 uji lulus (paket dirusak, terpotong, kode salah, aplikasi lain, path traversal) |
| Register penerbitan nomor | Selesai (merged #13), 4 uji lulus; penomoran berhenti (`NUMBERING_BLOCKED`) bila register tidak lengkap setelah pemulihan |
| Mesin backup, jadwal 02:00 WIB, retensi 7/4/12, lock bersama | Selesai (merged #13), FT-BACKUP-02 dengan `pg_dump` nyata lulus; backup hanya VERIFIED setelah dibaca ulang penuh oleh `pg_restore` dan di-hash ulang |
| Menu Backup & Pemulihan (Owner saja), simpan ke drive eksternal | Selesai (merged #13) (layar Backup, kunci backup, unduhan bertanda tangan); E2E-BACKUP-01 |
| Pemulihan dan uji pemulihan dari aplikasi | Selesai (merged #13): database sementara, validasi, rekonsiliasi nomor, pindah dengan rename (database lama disimpan), mode pemeliharaan fail-closed, uji pemulihan (drill); 38 uji worker dan request |
| Keterbatasan backup eksternal | Browser tidak bisa memastikan lokasi simpan adalah drive USB; aplikasi memeriksa SHA-256 berkas yang tertulis dan pemilik mengonfirmasi lokasinya |
| Uji pemulihan terakhir | Otomatis di CI (lokal). Di production: belum ada, dijalankan pemilik setelah deploy pertama |
| Hostinger / Coolify | Pemeriksaan hanya-baca: ruang VPS longgar (CPU ±5%, RAM ±1,9/16 GB, disk ±10/200 GB), backup VPS mingguan dari penyedia, tanpa snapshot. Versi Coolify belum terbaca |
| CI/CD | PR rilis memaku digest untuk web dan worker ops (`deploy/Dockerfile`, `deploy/ops/Dockerfile`), deploy lewat webhook GitHub App Coolify; tidak ada token deploy di GitHub atau sesi agent; perubahan dokumen tidak memicu deploy |
| Uji tata letak production (lokal, VS14) | Database sekali pakai dengan identitas terpisah: SQL role dari `kasir:db-roles-sql`, `kasir:migrate` dari kosong sebagai migrator, `kasir:install` sebagai `kasir_app`, image worker (perintah `kasir:ops`, health check proses, berhenti rapi dengan SIGTERM) sebagai `kasir_ops` dengan path host: 3 backup VERIFIED, `kasir:integrity` PASS. Hash migrasi di PR rilis sama dengan hash `kasir:migrate` |
| Kesehatan deploy | Belum ada deploy |

## 5. Kepatuhan desain

Arti kolom: **Dok** = tertulis di repo; **Impl** = dibangun; **Runtime** = diuji otomatis (Pest, Vitest, Playwright); **Visual** = dilihat di aplikasi berjalan lewat screenshot; **Pemilik** = perlu review pemilik.

| Persyaratan | Dok | Impl | Runtime | Visual | Pemilik |
|---|---|---|---|---|---|
| Mobile first 360×800, lalu tablet dan desktop | Ya (COMMON §5) | Ya | Ya (Playwright phone + desktop) | Ya (review VS14, 3 ukuran) | Ya, di review akhir |
| Identitas Warm Bronze, Inter, ikon Lucide, shadcn/ui | Ya (COMMON §6) | Ya | Ya (UT-TOKENS-01) | Sebagian | Ya |
| Sidebar, rail ikon, navigasi bawah phone, Pencarian Cepat | Ya (04 §5) | Ya | Ya (E2E-UI-01, E2E-CMDK-01) | Sebagian | Ya |
| Kolom No., thumbnail produk | Ya (COMMON §5.4) | Ya | Ya (FT-LIST-01) | Sebagian | – |
| Beranda Owner dan Admin | Ya (W-12, W-12A) | Ya (VS9) | Ya (E2E-RPT-01, E2E-OPS-01) | Sebagian | Ya |
| Dialog, drawer, action bar sticky, toast tidak menutup aksi utama | Ya (COMMON §5.4) | Ya | Ya | Sebagian | – |
| Status loading, kosong, error, sukses | Ya | Ya | Ya | Sebagian | – |
| Motion dan `prefers-reduced-motion` | Ya (COMMON §7) | Ya (`app.css`) | Sebagian | Gambar diam saja; gerak dinilai di perangkat nyata (UXV) | Ya |
| Scanner tidak terganggu animasi dan overlay | Ya (COMMON §8) | Ya | Ya (KSR-01 selesai) | – | Perangkat nyata (HW-01) |
| Layar Backup & Pemulihan (Owner), halaman status pemulihan | Ya (09 §9, 04) | Ya (VS12) | Ya (E2E-BACKUP-01, BackupScreenTest) | Ya (review VS14) | Ya |
| Review visual akhir per peran di phone, tablet, desktop | Ya (directive pemilik) | Ya (VS14) | Ya (`tests/e2e/visual-review.spec.ts`, pemeriksaan otomatis) | Ya: 364 layar, 513 screenshot, dinilai lead | Ya, di perangkat nyata |

**Alat dan referensi:**
- **Tersedia di sesi cloud ini:** Playwright dan Chromium (CI dan lokal lewat Docker), skill `ui-design-review` (review, polish, compare; data UXKIN tidak terjangkau dari jaringan sesi), `frontend-design`, aturan desain di repo (COMMON-STANDARD §5–§8, docs/04).
- **Tidak terpasang di sesi ini:** UI UX Pro Max, UX/UI Principles, Design Taste Frontend, Review UX/UI, UX Copy, Modern Web Guidance, Ponytail, Addy Osmani Agent Skills, DesainPakeAI, Vercel Agent Browser. Prinsipnya diterapkan lewat spesifikasi repo; tidak ada klaim bahwa skill itu aktif. COMMON-STANDARD §13.1 menyetujui (B) shadcn skill, Ponytail, dua skill Addy Osmani dan Vercel Agent Browser untuk sesi build; pemasangannya dievaluasi sebelum review visual akhir, hanya bila menambah nilai di atas Playwright yang sudah ada.
- **Referensi privat yang tidak ada di sesi ini:** pratinjau interaktif `KASIR-LATANSA-INTERACTIVE-PREVIEW.html` dan logo (D-10). Wireframe dan aturan di docs/04 cukup untuk implementasi. Aset privat tidak pernah dimasukkan ke repo publik.
- **Review visual terpadu (VS14):** Owner, Admin Operasional, Kasir dan tamu (login, 403, 404, 429), di 360×800, 768×1024 dan 1280×800, pada data sintetis. Pemeriksaan otomatis per layar: overflow horizontal, target sentuh < 44 px di phone, teks terpotong, axe serius/kritis, toast menutupi action bar, kontrol tanpa `data-action`. Sebelum: 136 temuan (sebagian positif palsu alat). Sesudah: 0.
- **Cacat yang diperbaiki di VS14:**
  - menu drawer phone 34 → 44 px;
  - tautan Shift di detail penjualan diperlebar ke 44 px;
  - tabel dokumen stok dan riwayat stok tidak lagi keluar dari panel di tablet: nomor tidak dipotong, kolom Baris dan Pengguna mulai dari 1024 px;
  - Beranda tablet: Komposisi penjualan dan Produk terlaris jadi satu kolom penuh sampai 1024 px, sehingga nama produk tidak terpotong;
  - label tombol kemasan terpakai disamakan dengan teksnya ("Nonaktifkan", axe).
- **Dinilai dan dibiarkan (sesuai spesifikasi):** checklist Persiapan outlet tetap di atas angka sampai selesai (W-12, UXD-16); kolom scan tetap terlihat di layar Transaksi selesai, supaya barang berikutnya bisa langsung di-scan.

## 6. Alat pendukung agent

| Butir | Hasil verifikasi |
|---|---|
| Router Picks Adaptive | Plugin 6.0.0 terpasang (12 profil worker). Lead `claude-opus-5-5` effort `high`. Worker yang tercatat di transkrip runtime: `sonnet-55-high` → `claude-sonnet-5-5` effort `high`; `sonnet-55-xhigh` → `claude-sonnet-5-5` effort `xhigh`; agent bawaan pengambil web → `claude-haiku-5-5`. Haiku tidak memegang logika kritis |
| codebase-memory-mcp | v0.12.1, biner Linux portabel, SHA-256 cocok dengan `checksums.txt` rilis (atestasi tidak bisa diverifikasi dari sesi ini). Hanya di container cloud; watcher, auto-index dan UI dimatikan; index di luar repo (`~/.cache`), pengecualian di `.cbmignore`. Uji: graph ±4.200 node; pemanggil `Numbering::next` dari graph cocok dengan grep. Server MCP aktif mulai sesi berikutnya; persistensi lewat setup script environment ditunda ke checkpoint |
| Kuota | Limit 7 hari akun dalam level peringatan. Overage tidak aktif (Rp0) |

## 7. Tindakan pemilik

Urutan lengkap: `docs/07-DEPLOYMENT.md` §3 (setup sekali) dan §5 (setiap rilis). Agent coding tidak memegang akses server, kata sandi database, atau kode pemulihan.

1. **GitHub (kapan saja):**
   - **G1:** Settings → Actions → General → izinkan GitHub Actions membuat pull request. Tanpa ini workflow rilis berhenti dengan HTTP 403 dan PR rilis tidak terbuat.
   - **G3:** set package GHCR `kasir-latansa` menjadi **Public** dan tautkan ke repository.
2. **Setup server lewat Hostinger Agent** (prompt siap salin: docs/07 §12), setiap langkah dengan persetujuan Anda: jaringan, project, database `kasir-db`, folder host `/srv/latansa/kasir/*`, dua aplikasi (`kasir-latansa` web dan `kasir-latansa-ops` worker), variabel, DNS, Concurrent builds = 1.
3. **Otorisasi rilis pertama (D-08):** merge PR rilis atau minta agent merge. Lalu bersama operator: buat role database (Anda mengetik kata sandi superuser dan kata sandi migrator; simpan kata sandi migrator di password manager), jalankan `kasir:migrate`, `kasir:install`.
4. **Setelah deploy pertama, di Pengaturan → Backup & Pemulihan:** atur kunci backup (kode pemulihan ditulis di kertas), buat backup sampai VERIFIED, simpan ke drive eksternal dan konfirmasi, jalankan **Uji pemulihan** (G-10).
5. **Sebelum go-live:** uji perangkat nyata HW-01…HW-06 dan validasi UX (G-11), lalu keputusan go-live.
6. Saran keamanan: batasi Hostinger Connector di sesi coding (connector membuka operasi destruktif VPS); sesi ini hanya memakai operasi baca.

## 8. Rilis dan gate

Belum ada rilis. Catatan rilis pertama: `docs/RELEASE-NOTES.md`. Digest image dan hasil smoke dicantumkan di PR rilis.

| Gate | Status | Bukti / yang tersisa |
|---|---|---|
| G-01 lint, tipe, Vitest, Pest, build | Lulus di CI setiap PR | Job `checks` |
| G-02 Playwright phone + desktop, E2E-POS-01 pada image | Lulus | Job `e2e`; workflow rilis main (image smoke + E2E-POS-01) |
| G-03 audit dependensi | Lulus | `composer audit`, `npm audit` di CI |
| G-04 Gitleaks | Lulus | Job `secrets` (riwayat penuh) dan pemindaian lokal sebelum setiap push |
| G-05 kontrak dan potongan P2 di catatan rilis | Lulus | FT-CONTRACT-01; potongan CAP-06 di `docs/RELEASE-NOTES.md` |
| G-06 migrasi expand-only, backup sebelum migrasi | Lulus di kode | Guard migrasi di CI; `kasir:migrate` menolak tanpa backup < 60 menit; PR rilis mencantumkan hash migrasi |
| G-07 smoke setelah deploy | Menunggu deploy | Workflow `smoke.yml` |
| G-08 Latansa Jogja tetap normal | Menunggu deploy | Smoke dan cek operator sebelum merge |
| G-09 tanpa port database publik, limit, Concurrent builds = 1 | Menunggu setup server | docs/07 §3 |
| G-10 backup < 26 jam, uji pemulihan | Menunggu deploy | Pemilik di Backup & Pemulihan |
| G-11 perangkat nyata, UXV, performa | Menunggu pemilik | docs/06 §6–§7 |
| G-12 PR rilis hanya atas otorisasi pemilik | Dijaga | Agent tidak me-merge PR rilis |

## 9. Pertanyaan untuk review kedua

1. **KSR-02:** dengan Radix DropdownMenu (modal) dan layout Inertia yang persisten, apa penyebab yang masuk akal untuk menu yang tertutup segera setelah dibuka, khusus di runner CI?
2. **Backup:** apakah enkripsi libsodium (Argon2id dari kode 120-bit → X25519, `crypto_box_seal` untuk kunci berkas, secretstream XChaCha20-Poly1305 per 1 MiB dengan hash header sebagai additional data) cukup, dibanding memakai `age`?
3. **Pemulihan:** apakah cutover dengan `ALTER DATABASE … RENAME` (database lama disimpan) aman bagi koneksi PHP-FPM yang masih terbuka?

## 10. Riwayat isu yang selesai

| ID | Selesai | Ringkasan | Bukti |
|---|---|---|---|
| KSR-04 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Uji Beranda membaca halaman sebelum `goBack` selesai; uji "kemarin kosong" gagal lewat tengah malam | CI PR #10 hijau (e2e phone + desktop) |
| KSR-03 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Kas seharusnya shift OPEN milik pemirsa sendiri terlihat di Beranda dan Laporan (BR-09) | Uji Pest baru, CI PR #10 hijau |
| KSR-01 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Karakter awal scan hilang: jeda diukur dengan waktu handler (aplikasi) dan `keyboard.type` menunggu halaman (alat uji). Diperbaiki dengan `event.timeStamp`, listener di layout effect, dan burst lewat DevTools protocol | Probe 7/15 → 0/15 di CPU 4× dan 8×; CI PR #10 hijau |
| KSR-00 | VS8 ([#9](https://github.com/yusufarst/kasir-latansa/pull/9)) | Uji balapan `IssueCountRaceTest` bergantung pada urutan hasil `countBy` | CI PR #9 hijau |
