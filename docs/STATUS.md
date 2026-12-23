# STATUS — Kasir Latansa

Laporan status operasional untuk pemilik dan untuk review kedua (ChatGPT) melalui GitHub. Catatan teknis lengkap tetap di [08-EXECUTION.md §8](08-EXECUTION.md#8-progress-log). Status terbaru selalu di atas.

**Terakhir diperbarui:** 2026-12-23 (KSR-19, KSR-20 dan KSR-21: tiga advisory dependensi dan pembatas percobaan masuk, di branch `deps-2026-12-23`; KSR-22, KSR-23 dan KSR-24: hitung buta kas dan stok serta nilai biaya, di branch `blind-counts-and-costs`; semuanya belum merged dan belum dirilis. `main` `a986b06` = rilis `893d88d` lewat PR [#57](https://github.com/yusufarst/kasir-latansa/pull/57), berisi VS19–VS21 (#55, #56, #58). Sebelumnya, 2026-12-17: Fase 1 Batch 1 PR [#55](https://github.com/yusufarst/kasir-latansa/pull/55) `vs19-ops-ci-docs` merged ke `main` di `3a0172e` [run `50097960600` hijau]; Batch 2 pada branch `vs20-security-ux-fixes` sedang ditinjau / menunggu gate CI. Sebelumnya: PREACC-KSR-01/02 (#49), KSR-16 (#50), KSR-17 (#51), KSR-18 (#53); PR rilis [#52](https://github.com/yusufarst/kasir-latansa/pull/52) menunggu otorisasi pemilik)

## 1. Ringkasan

| Butir | Status |
|---|---|
| Status eksekusi | **REMEDIASI BACKEND (directive pemilik 2026-12-12 "backend completeness first").** Urutan baru (COMMON-STANDARD 1.9.0 §0.2 butir 2): rekonsiliasi audit → backend kedua aplikasi lengkap → regresi → verifikasi ulang independen → Backend Completeness Gate → deploy Kasir lalu Jogja (otorisasi terpisah) → overhaul Antigravity → penerimaan dan go-live. Infrastruktur Fase 1 dipertahankan apa adanya. Dasbor: [AUDIT-REMEDIATION](AUDIT-REMEDIATION.md) |
| Fase 1 (otorisasi pemilik 2026-12-11) | Selesai sampai gerbang rilis dan dipertahankan; urutan deployment-first diganti directive 2026-12-12. Ringkasan lama: strategi deployment-first ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11)): infrastruktur bersama → instalasi pertama Kasir → Jogja → deployment otomatis terkendali → overhaul Antigravity → penerimaan visual pemilik sebelum go-live operasional. Selesai: Concurrent builds = 1, firewall VPS tersinkron (hanya 22/80/443), DNS `kasir` dan `app`, network `kasir-latansa-net`, database `kasir-db` (berjalan, tanpa port publik), aplikasi `kasir-latansa` dan `kasir-latansa-ops` (belum pernah di-deploy), storage, variabel non-rahasia, limit. INF-01 dan INF-02 SOLVED. Endpoint webhook GitHub App `https://webhook.latansajogja.co.id` terverifikasi (auto-deploy tetap mati). GitHub App terhubung (hanya 2 repo) dan kedua aplikasi Kasir memakainya; INF-03 SOLVED; `APP_KEY` dan Basic Auth terpasang; PR rilis #16 siap tetapi belum di-merge. `TRUSTED_PROXIES` terpasang; smoke terautentikasi disiapkan (INF-04, diverifikasi saat deploy pertama). Backend Completeness Gate (VS17, COMMON 1.8.0) wajib lulus sebelum serah ke Antigravity. Rincian: §3c |
| Reset pemilik 2026-12-11 | Tampilan kedua aplikasi **VISUAL REJECTED**; persetujuan visual dan palet lama dicabut (COMMON-STANDARD 1.6.0 §0.1). Executor Aurra Beauty mendapat otorisasi sementara untuk lanjutan backend saja; executor yusufarst siaga. Daftar keputusan dan REV-01…14: [OWNER-VISUAL-REJECTION](OWNER-VISUAL-REJECTION.md) |
| Slice | 17 total (VS0–VS16). VS16: lanjutan backend setelah reset pemilik (kebenaran data, rentang tanggal, kontrak data Beranda, preview dan data demo, registri kemampuan, handoff Antigravity), tanpa redesain visual. Sebelumnya: VS15 baru: remediasi akhir dan integritas data (temuan preflight A1–F1), dikerjakan executor Aurra Beauty sampai handback (issue [#17](https://github.com/yusufarst/kasir-latansa/issues/17)) |
| Merged ke `main` dan CI hijau | VS16: [#24](https://github.com/yusufarst/kasir-latansa/pull/24) dependensi keamanan, [#23](https://github.com/yusufarst/kasir-latansa/pull/23) VS16-B (`2a8239e`), [#22](https://github.com/yusufarst/kasir-latansa/pull/22) VS16-A (`fe8aab5`), [#25](https://github.com/yusufarst/kasir-latansa/pull/25) VS16-C (`d477439`), [#26](https://github.com/yusufarst/kasir-latansa/pull/26) VS16-D (`3aa22f4`). Sebelumnya 16: VS0–VS15. VS15: [#18](https://github.com/yusufarst/kasir-latansa/pull/18) (10:18 WIB) lanjutan KSR-06 [#19](https://github.com/yusufarst/kasir-latansa/pull/19) (13:22 WIB) dan perbaikan uji KSR-07 [#21](https://github.com/yusufarst/kasir-latansa/pull/21) (14:20 WIB); CI `main` hijau di `5576913` |
| Merged remediasi | Batch 1 (persetujuan): [#37](https://github.com/yusufarst/kasir-latansa/pull/37) (`b49f007`): KASIR-GAP-004, KASIR-GAP-010, KASIR-NEW-04, KASIR-GAP-020. Atas otorisasi pemilik 2026-12-13, digabung berurutan dengan squash setelah tiap branch diselaraskan dengan `main` lewat merge commit biasa (isi tidak berubah) dan gate hijau di head terakhir: batch 2 akun dan backup [#38](https://github.com/yusufarst/kasir-latansa/pull/38) (`6c82508`): KASIR-NEW-01, KASIR-NEW-02, KASIR-NEW-03, KASIR-GAP-001, KASIR-NEW-08; batch 3 kas dan hitung buta [#39](https://github.com/yusufarst/kasir-latansa/pull/39) (`fb8a5b3`): KASIR-DEF-004, KASIR-NEW-05, KASIR-GAP-005; batch 4 stok dan HPP [#40](https://github.com/yusufarst/kasir-latansa/pull/40) (`bfa7f47`): KASIR-DEF-007, KASIR-GAP-003, KASIR-GAP-014, KASIR-DEF-005 (opsi B), KASIR-DEF-006, KASIR-GAP-002; batch 5 cetak dan laporan [#41](https://github.com/yusufarst/kasir-latansa/pull/41) (`2001e9d`): KASIR-DEF-008, KASIR-DEF-002, KASIR-DEF-003; batch 6 kontrak dan matriks [#42](https://github.com/yusufarst/kasir-latansa/pull/42) (`235bf1a`): KASIR-DEF-001, COMMON-GAP-002, KASIR-GAP-011, KASIR-GAP-023; batch 7 sisa P1 dan P2 wajib [#43](https://github.com/yusufarst/kasir-latansa/pull/43) (`e3c45d4`): KASIR-DEF-010, KASIR-DEF-011, KASIR-NEW-06, KASIR-NEW-07, KASIR-DEF-009, KASIR-GAP-022. Lalu perbaikan build image rilis [#44](https://github.com/yusufarst/kasir-latansa/pull/44) (`7055458`, KSR-13). Batch 8 keputusan pemilik 2026-12-13 [#45](https://github.com/yusufarst/kasir-latansa/pull/45) (`3d44140`): KASIR-DEF-005 opsi A, KASIR-GAP-007, KASIR-GAP-008, KASIR-GAP-009, D-10; CI `main` hijau di `3d44140`. Checkpoint tiap merge ada di komentar PR-nya. Migrasi aditif ikut dalam rilis berikutnya dan hanya dijalankan lewat `kasir:migrate` setelah otorisasi pemilik |
| Dikerjakan, belum merged | `vs20-security-ux-fixes` (lokal, menunggu tinjauan & gate CI): `KASIR-F17-102`, `KASIR-F17-103`, `KASIR-F17-005`, `KASIR-F17-101`, `KASIR-F17-007`, `KASIR-F17-301`, `KASIR-F17-302`, `KASIR-F17-303`, `KASIR-F17-304`, `KASIR-F17-305`, `KASIR-F17-306` |
| Belum dikerjakan | Overhaul frontend light mode (Antigravity, mulai dari [ANTIGRAVITY-FRONTEND-HANDOFF](ANTIGRAVITY-FRONTEND-HANDOFF.md)); logo privat belum disediakan di sesi cloud ([PREVIEW-GUIDE](PREVIEW-GUIDE.md) §7). Setelah itu, seperti sebelumnya: setup server, rilis pertama dan go-live, semuanya atas otorisasi pemilik) |
| Progres aktual | Remediasi audit Kasir: batch wajib #37–#45, KSR-15 (#47), dan Fase 1 Batch 1 [#55](https://github.com/yusufarst/kasir-latansa/pull/55) (`3a0172e`: `KASIR-F17-001`..`004`, `201`, `202`) telah merged ke `main`; Batch 2 (`vs20-security-ux-fixes`) selesai secara lokal dan menunggu peninjauan serta gate CI. Frontend: **ditolak**, menunggu overhaul. Terverifikasi di production: **0%** |
| Tugas sekarang | Penulis implementasi tunggal (berganti 2026-12-13 atas otorisasi pemilik; issue [#17](https://github.com/yusufarst/kasir-latansa/issues/17)). Serah terima verifikasi ulang independen siap terhadap `main` `fc45596` ([AUDIT-HANDOFF](AUDIT-HANDOFF.md)); kode hanya diubah untuk temuan yang dikonfirmasi independen atau atas otorisasi pemilik. Tanpa batch implementasi baru atau item opsional sebelum ada otorisasi baru. Keputusan Latansa Jogja dicatat untuk koordinator: sesi Kasir tidak pernah mengedit Jogja |
| Tugas berikutnya | Verifikasi ulang independen terhadap `main`, lalu Backend Completeness Gate (VS17). COMMON-GAP-001 tetap terbuka: bukti runtime G-07…G-11 butuh instalasi pra-penerimaan (dikoordinasikan dengan Master Coordinator). PR rilis saat ini: [#52](https://github.com/yusufarst/kasir-latansa/pull/52) (`a0e1f71`, tanpa migrasi; lihat §8). PR rilis dibuat ulang otomatis oleh setiap merge kode dan tidak pernah di-merge tanpa otorisasi pemilik |
| Biaya tambahan | Rp0 |
| Kesiapan production | **NO-GO**: Backend Completeness Gate belum lulus (verifikasi ulang independen belum dilakukan; COMMON-GAP-001 butuh instalasi pra-penerimaan) dan tampilan ditolak pemilik. Infrastruktur siap tidak sama dengan aplikasi lengkap. INF-04 VERIFYING; G-07 belum lulus |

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
| VS14 | Merged, CI hijau | [#15](https://github.com/yusufarst/kasir-latansa/pull/15) | Review visual akhir, gate G-01…G-12, catatan rilis (`docs/RELEASE-NOTES.md`), setup server dan worker ops (docs/07), PR rilis memaku image worker dan mencantumkan hash migrasi |
| VS16 | Merged, CI hijau | [#22](https://github.com/yusufarst/kasir-latansa/pull/22), [#23](https://github.com/yusufarst/kasir-latansa/pull/23), [#24](https://github.com/yusufarst/kasir-latansa/pull/24), [#25](https://github.com/yusufarst/kasir-latansa/pull/25), [#26](https://github.com/yusufarst/kasir-latansa/pull/26) | Backend setelah reset pemilik; lihat §3b. Tanpa redesain visual |
| VS15 | Merged, CI hijau | [#18](https://github.com/yusufarst/kasir-latansa/pull/18), [#19](https://github.com/yusufarst/kasir-latansa/pull/19), [#21](https://github.com/yusufarst/kasir-latansa/pull/21) | Remediasi akhir dan integritas data; lihat §3a. PR rilis #16 diperbarui oleh workflow, tidak di-merge |

## 3. Isu

| ID | Tingkat | Status | Fungsi | Ringkasan |
|---|---|---|---|---|
| A1 | Tinggi | SOLVED | Penomoran setelah pemulihan | Nomor bisa terbit ulang untuk outlet yang dibuat ulang dengan kode sama; lantai nomor sekarang per kode cetak (§3a) |
| B1–B4 | Tinggi | SOLVED | Pemulihan: pindah database dan berkas | Rollback berkas dan database belum terbukti aman di semua jalur gagal; sekarang dijurnal, diverifikasi, dan tidak menghapus apa pun saat ragu (§3a) |
| C1–C2 | Tinggi | SOLVED | Pemulihan: crash worker, transaksi berjalan | Fase belum tahan restart; transaksi yang sedang berjalan tidak dikuras sebelum pindah (§3a) |
| D1 | Sedang | SOLVED | Impor produk | File yang sama bisa diimpor dua kali (produk dan stok awal ganda); keputusan pemilik D-11: tolak (§3a) |
| KSR-02 (E1) | Sedang | SOLVED | E2E-SHIFT-01 di phone | Menu chip shift tertutup sendiri; tereproduksi di CI VS15 dengan rekaman event, penyebab terbukti, diperbaiki di `components/ui/dropdown-menu.tsx`; uji deterministik dan uji berulang lulus di 4 run CI (§3a) |
| F1 | Rendah | SOLVED | Pipeline rilis | PR rilis buatan bot berstatus ACTION_REQUIRED; komentar dan dokumen workflow keliru (§3a) |
| KSR-06 | Sedang | SOLVED | Layar Kasir: stok di katalog | Setelah koreksi stok (juga penjualan, penerimaan, dll.) katalog layar Kasir bisa kembali ke stok lama: ETag katalog tidak ikut berubah saat stok berubah. Tersingkap oleh E2E-POS-05 di CI `main` (§3a) |
| KSR-07 | Rendah | SOLVED | Uji E2E-ROLE-01 (menu akun lewat keyboard) | Race di uji, bukan di aplikasi: Enter kadang mengenai item kedua karena fokus tombol panah dipindahkan Radix sedikit terlambat. Tersingkap di CI PR handback #20; uji kini menunggu fokus di setiap langkah (§3a) |
| KSR-08 | Sedang | SOLVED | Layar Kasir: katalog setelah pemulihan | ETag katalog dari id gerakan stok terakhir bisa sama setelah pemulihan (data berbeda, ETag sama → 304 dengan stok lama); urutan commit juga bisa membuat ETag tertinggal (§3b) |
| KSR-09 | Tinggi | SOLVED | Pemulihan: pagar tulis saat drain | Sesi aplikasi yang sudah terhubung bisa menulis ke database lama setelah drain dimulai (§3b) |
| KSR-10 | Rendah | SOLVED | Pengguna: kolom PIN (REV-09) | Kolom PIN menampilkan "—" untuk Owner/Admin Operasional yang sudah punya PIN (§3b) |
| KSR-11 | Sedang | VERIFYING | Preview Codespaces (REV-14) | Redirect setelah login bisa ke `localhost` karena forwarder sampai sebagai localhost; diperbaiki dengan origin preview yang dikonfigurasi (merged #25). Terbukti di uji CI; belum dicoba di Codespace nyata, jadi belum SOLVED (§3b) |
| KSR-12 | Sedang | SOLVED | Audit dependensi (G-03) | Advisory baru Composer membuat job `checks` gagal di semua PR; Laravel 13.46.0 dan Guzzle 8.7.0 lewat [#24](https://github.com/yusufarst/kasir-latansa/pull/24) |
| KSR-13 | Sedang | SOLVED | Pipeline rilis: build image | Setelah #43 (sesi dienkripsi secara bawaan), job `build` di `main` gagal: langkah Wayfinder di build image berjalan tanpa `APP_KEY`, sedangkan sesi terenkripsi butuh kunci. Penyebab terbukti (tereproduksi lokal di kedua arah). Diperbaiki: `SESSION_ENCRYPT=false` hanya untuk perintah build aset, image runtime tetap terenkripsi; uji penjaga baru di `ReleaseOpsTest`. Tidak ada dampak production (tidak ada deploy otomatis). Bukti: run rilis `main` [49098539470](https://github.com/yusufarst/kasir-latansa/actions/runs/49098539470) hijau pada `7055458` (build image, smoke PostgreSQL 18, E2E-POS-01 pada image, push digest; PR rilis #16 diperbarui, tidak di-merge) |
| KSR-14 | Rendah | SOLVED | Uji data pratinjau (`ShowcaseSeederTest`) | Gagal sekali di CI `main` pada `2001e9d` (query laporan kena batas waktu); `ANALYZE` setelah seeding yang ditambahkan di #43 menahan statistik planner selama uji. Terbukti dengan probe lokal; run berikutnya hijau |
| KSR-15 | Sedang | SOLVED | Kunci backup: dua penyimpanan bersamaan | Uji konkurensi FT-BACKUP-01 gagal sekali di CI PR [#46](https://github.com/yusufarst/kasir-latansa/pull/46) (run [49110590475](https://github.com/yusufarst/kasir-latansa/actions/runs/49110590475)), padahal PR itu hanya mengubah dokumen. Penyebab **terkonfirmasi** (cacat konkurensi, bukan cacat uji): dua permintaan simpan kunci backup yang hampir bersamaan bisa sama-sama sukses, dan kunci yang tersimpan lebih dulu tidak aktif lagi tanpa penolakan `STALE_VERSION`. Dibuktikan di database uji sekali pakai; sudah ada sejak VS12; tidak ada dampak production. Diperbaiki atas otorisasi pemilik di [#47](https://github.com/yusufarst/kasir-latansa/pull/47) (`fc45596`): uji deterministik baru gagal di logika lama dan lulus sekarang. Bukti: gate #47 (run 49113150468) dan regresi penuh di `main` `fc45596` (run [49114805888](https://github.com/yusufarst/kasir-latansa/actions/runs/49114805888)) hijau |
| KSR-05 | Sedang | FIXED (#14) | HPP dan laba kotor | Stok yang masuk hanya lewat hitung stok (termasuk stok awal registrasi cepat), tanpa harga beli, terjual dengan HPP 0 tanpa tanda "HPP belum lengkap". Sekarang ditandai (cost_missing), sehingga laba kotor tidak terlalu tinggi dan muncul di perhatian Beranda |
| PREACC-KSR-01 | Sedang | VERIFYING | Sidebar Pengaturan: Backup & pemulihan hilang | Sub-item sidebar `Pengaturan` (`resources/js/lib/navigation.ts`) tidak pernah mendaftarkan `ADM-BACKUP`, walau halaman hub `/admin` dan `contracts/actions.json` sudah mendaftarkannya; tabel ringkasan §5.1 `docs/04-UI-UX.md` juga tidak menyebutkannya. Diperbaiki di kedua tempat; uji E2E-ROLE-01 (`tests/e2e/role.spec.ts`) sebelumnya tidak menuntut item ini di sidebar, sekarang menuntutnya (§3d) |
| PREACC-KSR-02 | Rendah | VERIFYING | Dialog pemulihan: daftar paket tidak langsung muncul | Poll `SCR-BACKUP` (`resources/js/pages/admin/backup.tsx`) memuat ulang hanya `status`, `history`, `active`; prop `recovery` (daftar paket dialog pemulihan) adalah properti Inertia lazy yang tidak ikut termuat ulang, jadi tetap memuat data saat halaman pertama dibuka sampai navigasi penuh berikutnya. Diperbaiki dengan menambah `recovery` ke daftar `only` (§3d) |
| KSR-16 | Tinggi | VERIFYING | Audit dependensi (G-03): Symfony 8.2.1 | Setelah #49 di-merge, job `checks` di `main` (`07823d5`, run 49774649619) gagal di `composer audit`: 34 advisory (12 high, 17 medium, 5 low) pada 7 paket Symfony transitif dari Laravel: `error-handler`, `http-foundation`, `http-kernel`, `mailer`, `mime`, `routing` (v8.2.1) dan `serializer` (v8.2.0). Akibatnya `gate` merah dan workflow rilis berhenti sebelum push image (tidak ada PR rilis, tidak ada deploy). Bukan disebabkan #49: advisory baru terbit, `composer.lock` terakhir berubah di #42. Diperbaiki di [#50](https://github.com/yusufarst/kasir-latansa/pull/50) (`296993e`, merge atas otorisasi pemilik 2026-12-17): pembaruan patch yang hanya menyasar ketujuh paket ke v8.2.2; tidak ada paket lain yang berubah dan tidak ada advisory yang diabaikan. Bukti: gate #50 hijau (run [49943167744](https://github.com/yusufarst/kasir-latansa/actions/runs/49943167744), `composer audit` bersih); di `main` `296993e` (run [49951958136](https://github.com/yusufarst/kasir-latansa/actions/runs/49951958136)) tidak ada lagi advisory Symfony, tetapi gate masih merah karena KSR-17; setelah #51 gate `main` hijau. Menjadi SOLVED setelah PR rilis #52 di-deploy dan `/version` menunjukkan `a0e1f71`. Production yang berjalan (`ffd655f`) masih memakai Symfony 8.2.1 sampai rilis berikutnya di-deploy atas otorisasi pemilik; selama pra-penerimaan akses dibatasi Basic Auth |
| KSR-17 | Tinggi | VERIFYING | Audit dependensi (G-03): Guzzle 8.7.0 | Advisory baru PKSA-m2sm-vwsc-j9wy ([GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw), high, tanpa CVE: header permintaan `Proxy` dipakai sebagai proxy HTTP pada server aplikasi CLI; terdampak `>=8.0.0,<8.8.1`) terbit 2026-12-17 00:48 UTC, setelah gate #50 hijau. Job `checks` di `main` `296993e` (run [49951958136](https://github.com/yusufarst/kasir-latansa/actions/runs/49951958136)) gagal di `composer audit` dengan satu advisory ini saja; job `release` (run [49951958288](https://github.com/yusufarst/kasir-latansa/actions/runs/49951958288)) berhenti di penantian gate setelah `build` dan smoke image hijau, jadi tidak ada image yang di-push dan tidak ada PR rilis. Diperbaiki dengan `composer update guzzlehttp/guzzle guzzlehttp/psr7`: Guzzle 8.7.0 → 8.8.1 dan psr7 3.6.1 → 3.6.2 (Guzzle 8.8.1 mensyaratkan psr7 ^3.6.2); tidak ada paket lain yang berubah, tanpa `-W`, tidak ada advisory yang diabaikan. Lokal (PHP 8.4.28, PostgreSQL 18 dengan digest CI): Pint, ESLint, TypeScript, Vitest 374, build, Pest 845, `composer audit` bersih, `npm audit` 0. Di-merge di [#51](https://github.com/yusufarst/kasir-latansa/pull/51) (`f139515`) setelah gate hijau. Di `main` `f139515` CI (run [49957224490](https://github.com/yusufarst/kasir-latansa/actions/runs/49957224490)) dan rilis (run [49957224566](https://github.com/yusufarst/kasir-latansa/actions/runs/49957224566)) hijau: `composer audit` bersih, image di-push dan PR rilis [#52](https://github.com/yusufarst/kasir-latansa/pull/52) terbuka. Production masih memakai Guzzle 8.7.0 sampai rilis di-deploy atas otorisasi pemilik; menjadi SOLVED setelah PR rilis #52 di-deploy dan `/version` menunjukkan `a0e1f71` |
| KSR-18 | Sedang | SOLVED | Body PR rilis salah menyebut "first release" dan 20 migrasi pending | PR rilis [#52](https://github.com/yusufarst/kasir-latansa/pull/52) (`f139515`) menyebut "first release" dan mencantumkan 20 migrasi pending dengan hash `2dae7cba…`, padahal production menjalankan image `7a33d549…` yang berlabel revisi `fc45596` (rilis #16), dan daftar migrasi `fc45596` sama persis dengan `f139515` (20 file, diff kosong): rilis ini **tidak menambah migrasi**. Penyebab **terkonfirmasi**: `docker buildx imagetools inspect --format '{{json .Image}}'` mencetak JSON berindentasi (`"key": "value"`), sedangkan pola `sed` di `release.yml` mengharapkan `"key":"value"`, sehingga revisi production tidak pernah terbaca dan setiap rilis jatuh ke cabang "first release". Diuji terhadap image nyata: pola lama menghasilkan string kosong, pola baru `fc455965e065`. Diperbaiki: pola menerima spasi, dan workflow berhenti dengan error bila `deploy/Dockerfile` mengunci image yang revisinya tidak terbaca (tidak lagi diam-diam menganggap rilis pertama). Di-merge di [#53](https://github.com/yusufarst/kasir-latansa/pull/53) (`a0e1f71`). Bukti: run rilis [49961918067](https://github.com/yusufarst/kasir-latansa/actions/runs/49961918067) membuat ulang PR #52 dengan "Commits since `fc455965e065` (production)" dan "Migrations: No". Tidak ada migrasi, tidak ada deploy |
| KSR-19 | Sedang | VERIFYING | Pembatas percobaan masuk dan advisory Fortify | Advisory Fortify PKSA-z1cq-bhzt-f8td ([GHSA-j2hx-42rj-gx4f](https://github.com/laravel/fortify/security/advisories/GHSA-j2hx-42rj-gx4f), low, terdampak `<1.45.0`) menyangkut pembatas bawaan paket, sedangkan Kasir memakai pembatas sendiri, jadi keduanya ditinjau. Paket naik v1.44.0 → v1.45.0. Di pembatas Kasir, pencarian akun dan hitungan percobaan kini memakai satu nama yang sama, nama di luar aturan username dianggap tidak dikenal, dan ada batas tambahan 20 percobaan per menit per alamat (di samping 5 per menit per username dan alamat), sama seperti konfirmasi kata sandi. Uji regresi FT-AUTH-01 ditambah dan gagal pada kode sebelumnya. Perlu rilis agar berlaku di production |
| KSR-20 | Tinggi | VERIFYING | Audit dependensi (G-03): openspout 5.15.4 | PKSA-fzw3-cjhk-3239 ([GHSA-84qc-g7hh-cwgg](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg), high, terdampak `>=3.4.0,<=5.16.0`): pemakaian memori saat membaca file. Paket transitif lewat `spatie/simple-excel`, dipakai impor produk (hanya pemegang izin impor). Naik ke v5.16.2; uji FT-IMPORT-01 baru membatasi memori pembacaan dan gagal pada versi lama |
| KSR-21 | Sedang | VERIFYING | Audit dependensi (G-03): commonmark 2.10.12 | PKSA-pfdn-kcbw-n4m7 ([GHSA-3jp3-hwvj-8g9p](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3jp3-hwvj-8g9p), medium, terdampak `>=2.6.0,<2.11.1`). Paket transitif lewat Laravel; kode Kasir tidak mengolah Markdown. Naik ke 2.11.1 |
| KSR-22 | Tinggi | VERIFYING | Hitung kas buta berlaku untuk semua orang (BR-09) | Selama shift berstatus berjalan, server tidak mengirim kas seharusnya, selisih, total penjualan shift, catatan kas masuk/keluar dan hitungan sebelumnya kepada siapa pun, termasuk Admin Operasional dan Owner. Angka muncul setelah uang dihitung, dan tertutup lagi bila shift kembali berjualan. Laporan Pembayaran dan Kas masuk/keluar, komposisi metode bayar di Beranda, dan file CSV-nya tidak memasukkan shift yang belum dihitung dan menampilkan catatan "Belum termasuk {n} shift yang belum dihitung". Total penjualan harian tetap lengkap. Tafsiran, menunggu pemeriksaan Owner sebelum merge. Tanpa migrasi |
| KSR-23 | Tinggi | VERIFYING | Hitung stok buta sampai tahap tinjau (BR-16) | Server mengirim stok sistem dan selisih hanya setelah tahap Tinjau selisih dibuka oleh pemegang izin `stock.count_post`, dan sesudah diposting. Hitungan tidak bisa diposting tanpa ditinjau. Jumlah masih boleh diubah setelah ditinjau; setiap perubahan tercatat di log aktivitas. Lembar yang dibatalkan tidak menampilkan stok sistem. Penanda tahap tinjau memakai log aktivitas yang sudah ada, tanpa kolom baru dan tanpa migrasi. Stok di layar lain tetap mengikuti izin `stock.view` |
| KSR-24 | Tinggi | VERIFYING | Nilai biaya di dokumen stok untuk Admin Operasional (R8) | Admin Operasional tetap melihat harga beli yang diisi di dokumen Terima barang. Nilai pada semua dokumen Keluarkan barang (termasuk retur ke pemasok dan pembatalan penerimaan) dan baris penerimaan tanpa harga beli hanya dikirim kepada pemegang `reports.costing` (Owner). Total dokumen mengikuti baris yang boleh dilihat. Izin Admin tidak ditambah |
| PREACC-KSR-03 | Rendah (konfirmasi) | SOLVED | Peringatan "catatan nomor tidak ada" saat uji pemulihan pertama | Dikonfirmasi dari kode: perilaku `numbering_blocked` yang terdokumentasi (docs/09 §8) bekerja sesuai rancangan untuk instalasi baru yang belum pernah menerbitkan nomor dokumen (§3d) |

### 3d. Pra-penerimaan Kasir — temuan pemilik (2026-12-15)

Tiga temuan dari instalasi pra-penerimaan pertama Kasir (bukan dari audit fase 2), dilaporkan pemilik di komentar issue [#33](https://github.com/yusufarst/kasir-latansa/issues/33#issuecomment-7732776422) dengan penomoran `PREACC-KSR-nn`. Perbaikan di PR [#49](https://github.com/yusufarst/kasir-latansa/pull/49): gate CI hijau (run [49756294918](https://github.com/yusufarst/kasir-latansa/actions/runs/49756294918): Pest 845, Vitest 374, Playwright 180), di-merge 2026-12-16 atas otorisasi pemilik (`07823d5`). 01 dan 02 berstatus VERIFYING: terbukti di CI, menjadi SOLVED setelah merge, rilis dan pemilik melihatnya di instalasi pra-penerimaan.

**PREACC-KSR-01 — sidebar Pengaturan tidak menampilkan Backup & pemulihan (Sedang, VERIFYING)**
- Rujukan: `contracts/actions.json` `ADM-BACKUP` (`admin.backup.index`, `perm: backup.manage`, Owner saja), di bawah grup layar `SCR-ADMIN`.
- Penyebab terkonfirmasi (kode, bukan hanya dokumen): `navigation()` di `resources/js/lib/navigation.ts` mendaftarkan sub-item sidebar grup "Pengaturan" (`Outlet & struk`, `Metode pembayaran`, `Satuan`, `Pengguna`, `Log aktivitas`) tanpa `Backup & pemulihan`, walau route, perm dan halamannya (`/admin/backup`, terdaftar di `routes/web.php` dan sebagai ubin di hub `/admin`, `resources/js/pages/admin/index.tsx`) sudah ada. Tabel ringkasan sub-item §5.1 `docs/04-UI-UX.md` juga tidak menyebutkannya (tabel layar §6 yang lebih lengkap, baris `SCR-BACKUP`, sudah benar).
- Perbaikan: menambah sub-item `Backup & pemulihan` (perm `backup.manage`, target `admin.backup.index`) ke `navigation()`, dan baris Pengaturan di tabel §5.1.
- Uji: `tests/e2e/role.spec.ts` (`SUBS_PENGATURAN`, E2E-ROLE-01) sebelumnya tidak mencakup item ini untuk peran Owner — ini sendiri yang membiarkan kekosongan lolos; sekarang item itu wajib muncul di sidebar Owner.

**PREACC-KSR-02 — dialog pemulihan tidak langsung menampilkan paket yang baru VERIFIED (Rendah, VERIFYING)**
- Rujukan: `RCV-OPEN`/`RCV-START` di `contracts/actions.json`; daftar paket dialog pemulihan berasal dari prop Inertia lazy `recovery` (`App\Support\Backup\Recovery\RecoveryView::startForm()`, dikirim di `Admin/BackupController@index`).
- Penyebab terkonfirmasi (kode): `resources/js/pages/admin/backup.tsx` memuat ulang halaman secara berkala hanya untuk `only: ['status', 'history', 'active']` selagi ada backup yang berjalan. Prop `recovery` tidak termasuk, jadi walau `history`/`active` sudah melaporkan backup `VERIFIED`, daftar paket di `RecoveryStart` (dari prop `recovery.sources`) tetap memakai data saat halaman pertama kali dibuka — persis seperti dugaan pemilik: hilang sampai halaman dimuat ulang penuh.
- Perbaikan: menambah `'recovery'` ke daftar `only` poll tersebut, sehingga daftar paket ikut termuat ulang setiap kali status backup berubah.

**PREACC-KSR-03 — peringatan "catatan nomor tidak ada" saat uji pemulihan pertama (Rendah, konfirmasi, SOLVED)**
- Rujukan: `docs/09-DATA-PROTECTION.md` §8 (status `numbering_blocked` fail-closed bila register hilang, tidak terbaca, atau tidak mencakup database yang dipulihkan) dan `RCV-DRILL` (memulihkan ke database sementara, lalu dihapus; data live tidak tersentuh).
- Dikonfirmasi dari kode, bukan hanya dokumen: `App\Support\Backup\Recovery\NumberingReconciler::reconcile()` (`app/Support/Backup/Recovery/NumberingReconciler.php` baris 100–105) menetapkan `register = self::MISSING` ketika `IssuanceRegister::read()` mengembalikan `null` dan berkas registernya belum ada (`is_file($registerPath)` palsu); `App\Support\IssuanceRegister::append()` (`app/Support/IssuanceRegister.php`) hanya membuat `storage/app/ledger/issuance.log` pada alokasi nomor dokumen pertama. Pada instalasi baru yang belum pernah menerbitkan nomor dokumen, berkas itu belum ada, jadi status `MISSING` ini pasti terjadi. `$blocked` lalu diset `true` dan ditulis ke `system_identity.numbering_blocked` **hanya pada database sementara/pulihan** (`$restored->update(...)`, baris 178), bukan pada database live.
- Kesimpulan: ini adalah perilaku `numbering_blocked` fail-closed yang terdokumentasi, bekerja sesuai rancangan, bukan cacat. Tidak ada dampak pada data live (sesuai definisi `RCV-DRILL` sendiri). Tidak ada perubahan kode.

### 3c. Fase 1 — persiapan infrastruktur (2026-12-11)

Otorisasi pemilik 2026-12-11: persiapan infrastruktur dan perubahan dokumen non-rilis. **Tidak termasuk:** merge PR rilis #16 (Kasir) atau #22 (Jogja), migrasi production, deployment aplikasi, data sintetis di production, layanan berbayar.

| Butir | Status | Bukti |
|---|---|---|
| Concurrent builds = 1 | SELESAI | Coolify server `localhost`: `concurrent_builds` 1 (sebelumnya 2) |
| Firewall VPS | SELESAI | Firewall Hostinger tersinkron (`is_synced` true), aturan tidak berubah: hanya TCP 22, 80, 443. Port dashboard Coolify dan database tidak dibuka ke publik |
| Server Coolify | SELESAI | `is_reachable` dan `is_usable` true; Docker 29.10.2, Compose 5.8.1 tercatat Coolify |
| DNS `kasir` dan `app` | SELESAI | Dibuat pemilik di Cloudflare (DNS only). Resolver sistem menjawab IPv4 VPS untuk keduanya. Resolver DoH independen (Google, Cloudflare) tidak bisa dijangkau dari jaringan laptop (TLS diintersepsi); bukti akhir: sertifikat Let’s Encrypt saat deploy pertama |
| Network | SELESAI | Destination `kasir-latansa-net` |
| Database `kasir-db` | SELESAI | PostgreSQL 18 (digest image CI `64c8b0d3…`), database `kasir`, **tanpa port publik**, limit 1 vCPU / 768 MB, status `running:healthy`, kosong. Password superuser dibuat Coolify, tidak pernah dibaca agent |
| Aplikasi `kasir-latansa` (web) | SELESAI, **belum pernah di-deploy** | Domain `https://kasir.latansajogja.co.id`, port 8080, health check `/up`, limit 1 vCPU / 768 MB, base `/deploy`, watch path `deploy/**`, auto-deploy mati, post-deploy `php artisan kasir:integrity`, scheduled task `schedule:run` dibuat **nonaktif** |
| Aplikasi `kasir-latansa-ops` (worker) | SELESAI, **belum pernah di-deploy** | Tanpa domain, limit 0,5 vCPU / 512 MB, base `/deploy/ops`, health check HTTP Coolify mati |
| Storage | SELESAI | Satu volume file bersama untuk web dan ops, dan bind mount `/srv/latansa/kasir/*` serta `/srv/latansa/shared/locks` (ops). Bind mount Coolify tidak bisa read-only; pemisahan dijaga kode (docs/07 §3.1) |
| Variabel | SEBAGIAN | Semua variabel non-rahasia docs/07 §4 terpasang. `APP_KEY` terpasang 2026-12-12 di web dan worker (kunci yang sama, hanya runtime, tidak masuk build): dibuat skrip koordinator di memori dan dikirim langsung ke Coolify, tidak pernah tampil di chat, log atau GitHub; pemilik menyalinnya ke password manager. `TRUSTED_PROXIES` terpasang 2026-12-12 di web: subnet `kasir-latansa-net` yang dibaca pemilik di server (satu-satunya jalur Traefik ke container; port 8080 tidak dipublikasikan). Worker tidak melayani HTTP. Bukti akhir: header HSTS dan redirect https pada smoke terautentikasi. Password DB menyusul langkah 11 docs/07 §3 (role dibuat saat rilis pertama) |
| Deployment | TIDAK ADA | Daftar deployment Coolify kosong. Folder `deploy/` baru ada di PR rilis #16, jadi aplikasi tidak bisa dibangun sebelum rilis diotorisasi |
| Sumber GitHub App | SELESAI | App `latansa-production-deployer` terdaftar dan terhubung; hanya bisa mengakses `kasir-latansa` dan `latansajogja` (daftar repository dari Coolify). Kedua aplikasi Kasir dipindah ke app ini 2026-12-12 dengan auto-deploy tetap mati; Coolify menerima perpindahan hanya bila app terhubung. Daftar deployment tetap kosong |
| Basic Auth web | SELESAI, sementara | Aktif di `kasir-latansa` (user `latansa`), berlaku saat deploy pertama. Password awal dibuat skrip dan tidak pernah tampil; sesuai COMMON §0.2 butir 3 pemilik menggantinya dengan password sendiri di Coolify dan menyimpannya di password manager. Lihat INF-04 |
| PR rilis #16 | SIAP, belum di-merge | Dibuat ulang otomatis setelah PR #32 dan #34: "Release c852e3ba4e60", gate hijau, `mergeable` true (status UNSTABLE hanya karena satu run `ci` non-wajib menunggu persetujuan). Image `sha256:bfd81f41…` (berisi `scripts/smoke.sh`, dicek image smoke) bisa ditarik dari GHCR tanpa login. 15 migrasi, hash `84a4bf8d…` tidak berubah. Kode aplikasi identik dengan `5f50dd5`; perbedaan dengan `main` hanya `deploy/`. Laporan mergeable=false sebelumnya tidak bisa direproduksi dan tidak ada konflik. Merge, migrasi dan deploy tetap butuh otorisasi terpisah |
| Metrik Sentinel | SELESAI | Diaktifkan pemilik. Data masuk tiap 5 menit: CPU 3–7%, memori ±1,2 GB dari 15,6 GB, disk 2,5% |
| Destination `bantukasir-staging` | SELESAI | Dihapus pemilik. Destination tersisa: `coolify` (bawaan) dan `kasir-latansa-net` |
| DNS lama `staging` | SELESAI | Dua record staging lama dihapus pemilik di Cloudflare; nama `staging`, `kasirstaging`, `bantukasir`, `multiplecorp` tidak lagi resolve. Sertifikat Let’s Encrypt lama untuk `staging` masih tersimpan di Traefik tanpa router (tidak dipakai, habis 2027-02-19); dibiarkan karena menghapusnya berarti menyunting penyimpanan sertifikat Traefik |
| Folder host `/srv/latansa/kasir/*` | SELESAI | Dibuat pemilik dengan uid/gid 33 dan mode 0750, termasuk `/srv/latansa/shared/locks` |
| Endpoint webhook GitHub App | SELESAI, terverifikasi | `https://webhook.latansajogja.co.id` (docs/07 §3.3). Sertifikat Let’s Encrypt valid sampai 2027-03-11. Hanya `POST /webhooks/source/github/events` sampai ke Coolify, dan permintaan tanpa tanda tangan atau dengan tanda tangan salah ditolak ("Invalid signature."). Callback registrasi dialihkan ke tunnel SSH pemilik. Path lain (`/`, `/login`, `/api`, `/mcp`, websocket, webhook GitLab/Stripe) mendapat 503 dari catch-all Coolify. Dari luar hanya port 22, 80, 443 terbuka; 8000 dan 18000 tertutup |
| Sertifikat Origin Cloudflare lama | SELESAI (INF-03) | Lihat di bawah |

**INF-01 — server Coolify `localhost` tidak terjangkau** · Severity: tinggi · Status: **SOLVED** (2026-12-11)
- Penyebab terkonfirmasi (pemilik): `PermitRootLogin no` menolak SSH internal Coolify ke host.
- Perbaikan (pemilik): satu blok `Match` OpenSSH yang hanya mengizinkan root dengan kunci dari alamat container Coolify ke alamat host internal; root dari luar tetap ditolak. Validasi `sshd` dan reload lulus.
- Bukti: Coolify `is_reachable`/`is_usable` true, versi Docker terbarui ke 29.10.2, pembuatan resource berhasil.
- Risiko tersisa: aturan bergantung pada alamat IP container Coolify. Prosedur pemulihan bila alamat berubah: docs/07 §3.2.

**INF-02 — DNS domain dikelola Cloudflare** · Severity: sedang · Status: **SOLVED** (2026-12-11)
- Pemilik membuat `A kasir` dan `A app` ke IPv4 VPS di Cloudflare (DNS only, TTL otomatis). Record di zona Hostinger yang tidak aktif dibiarkan (tidak berpengaruh).
- Bukti: resolver sistem menjawab IPv4 VPS untuk kedua nama. Verifikasi independen tertunda karena jaringan laptop; sertifikat TLS saat deploy pertama menjadi bukti akhir.

**INF-03 — sertifikat Origin Cloudflare lama untuk `kasir`** · Severity: tinggi untuk rilis pertama (tidak memblokir webhook) · Status: **SOLVED** (2026-12-12)
- Bukti: Traefik menyajikan "CloudFlare Origin Certificate" (dibuat 2026-11-23, SAN `kasir.latansajogja.co.id` dan `kasirstaging.latansajogja.co.id`) untuk SNI `kasir`. Peninggalan pengaturan BantuKasir lama yang memakai proxy Cloudflare.
- Dampak: DNS `kasir` sekarang DNS only, jadi browser akan menolak sertifikat itu. Traefik tidak meminta sertifikat Let’s Encrypt untuk domain yang sudah tercakup sertifikat pengguna, sehingga deploy pertama Kasir akan gagal HTTPS.
- Tindakan pemilik: Coolify → Servers → localhost → Proxy → Dynamic Configurations, hapus hanya file yang mendefinisikan sertifikat itu (`tls.certificates`). Jangan hapus `latansa-github-webhook.yaml` atau file bawaan Coolify.
- Verifikasi: SNI `kasir` tidak lagi menyajikan sertifikat Origin. Sertifikat Let’s Encrypt untuk `kasir` terbit saat deploy pertama.
- Penyelesaian: pemilik menghapus `bantukasir-tls.yaml`. Bukti 2026-12-12: SNI `kasir` dan `kasirstaging` kini mendapat sertifikat default Traefik (wajar: belum ada router `kasir` sebelum deploy); `webhook` tetap Let’s Encrypt dan semua uji rute webhook lulus ulang. Sisa satu-satunya: sertifikat Let’s Encrypt lama `staging` tanpa router (habis 2027-02-19), dibiarkan.

**INF-04 — smoke production di balik Basic Auth** · Severity: sedang · Status: **VERIFYING** (mekanisme siap; bukti pada deploy pertama)
- Bukti: `smoke.yml` memanggil `/up`, `/version` dan `/login` Kasir tanpa kredensial; Basic Auth Coolify berlaku untuk semua path, jadi smoke akan mendapat 401 selama pra-penerimaan.
- Dampak: smoke G-07 setelah rilis pertama gagal walaupun aplikasi sehat. Health check container tidak terpengaruh (berjalan di dalam container, tanpa Traefik).
- Perbaikan (COMMON 1.8.0 §0.2 butir 3, docs/07 §5): `scripts/smoke.sh`. Dari GitHub hanya sisi publik (redirect HTTPS, sertifikat tepercaya, Basic Auth menjawab 401) dan pemeriksaan aplikasi dilaporkan NOT VERIFIED. Dari server: scheduled task `smoke` di worker (dibuat nonaktif, dijalankan koordinator setelah deploy) memeriksa aplikasi lewat Traefik dengan kredensial di variabel worker `SMOKE_BASIC_AUTH` yang hanya diisi pemilik. Kredensial tidak pernah ada di GitHub. Pemeriksaan G-08 dilewati dengan pemberitahuan sampai Latansa Jogja di-deploy.
- Verifikasi: G-07 baru LULUS bila task `smoke` sukses setelah deploy pertama dan log deploy menunjukkan `kasir:integrity` lulus. Sampai itu G-07 **belum lulus**.

**Backend Completeness Gate (VS17)** · Status: **OPEN**
- Aturan (COMMON 1.8.0 §0.2 butir 8): sebelum serah ke Antigravity, semua BR dan keputusan pemilik di docs/01 serta tambahan esensial yang disetujui pemilik tercatat di matriks kebutuhan dengan status DONE, CUT (dengan tanggal persetujuan pemilik) atau MISSING; tidak boleh ada MISSING; tidak ada menu, tombol atau route mati; integritas data teruji; diverifikasi reviewer independen.
- Audit independen fase 2 (Claude Duet, baseline `6296c50`) diterima 2026-12-12: putusan TIDAK LULUS, 105 temuan unik untuk kedua aplikasi, 48 berlaku untuk Kasir (19 P0, 13 P1). Semua sudah direkonsiliasi terhadap `main`; status per ID opak di [AUDIT-REMEDIATION](AUDIT-REMEDIATION.md). Detail temuan rahasia dan disimpan di luar Git. Setelah P0 dan P1 selesai, auditor memverifikasi ulang secara read-only.
- Urutan (COMMON-STANDARD 1.9.0): VS17 dan remediasi audit selesai **sebelum** deploy pertama. Kasir dan Jogja diremediasi paralel; deploy tetap berurutan.

**Anggaran resource (COMMON-STANDARD §0.2 butir 6)**

| Project | RAM | Penyimpanan | Status |
|---|---|---|---|
| Kasir Latansa | 3 GB; limit **ditegakkan** di Coolify: web 768 MB + DB 768 MB + ops 512 MB = 2.048 MB | 40 GB, **reservasi, tidak ditegakkan** | Dibuat; hanya DB yang berjalan |
| Latansa Jogja | 3 GB | 40 GB, reservasi | Belum dibuat |
| Pranata UNY | 3 GB, **reservasi saja** | 40 GB, reservasi | Tidak di-deploy |
| Sisa server (16 GB RAM, ±200 GB disk) | ±7 GB | ±80 GB | OS, Coolify, Traefik, Sentinel, DB internal, backup, lonjakan |

Swap: tidak ada. Limit memori container membatasi OOM di dalam container yang bermasalah. Rekomendasi: swapfile 4 GB dengan `vm.swappiness` rendah, dikerjakan pemilik atau Hostinger Agent (perubahan OS).

**Deployment otomatis terkendali:** satu pemicu per aplikasi. Kasir: yaitu push event GitHub App Coolify pada `main` dengan watch path `deploy/**`. Hanya PR rilis (dibuat setelah CI hijau, image dengan digest) yang mengubah `deploy/**`, jadi commit dokumen tidak pernah men-deploy. GitHub App belum ada (hanya sumber "Public GitHub"). Selama dashboard Coolify hanya bisa diakses lewat tunnel SSH, webhook GitHub tidak bisa sampai, sehingga koordinator mengantrekan satu deployment lewat MCP setelah merge yang Anda otorisasi. Jogja memakai `deploy.yml` (API Coolify dari GitHub Environment dengan persetujuan Anda). Ini menyimpang dari COMMON §12.4, jadi Anda memutuskan sebelum rilis pertama Jogja: daftarkan sebagai pengecualian, atau pindah ke pemicu GitHub App.

### 3b. VS16 — backend setelah reset pemilik (2026-12-11)

Runtime PHP 8.4 dan PostgreSQL 18 tidak tersedia di sesi cloud, jadi CI adalah bukti yang berlaku.

**KSR-08 dan KSR-09 — bukti uji menangkap perilaku lama:** commit uji saja `27dd4f6` (tanpa perbaikan). Run [48701809852](https://github.com/yusufarst/kasir-latansa/actions/runs/48701809852): **5 gagal, 704 lulus**, semuanya sesuai harapan:
- ETag setelah pemulihan: 304, seharusnya 200 (CatalogTest);
- uji balapan ETag: 304, seharusnya 200 (CatalogEtagTest);
- crash pada dua titik drain baru: `SimulatedCrash` tidak terlempar (RecoveryWorkerTest);
- tulisan dari sesi aplikasi yang sudah terhubung saat drain: `wrote`, seharusnya `refused`.

Run sebelumnya (`d045718`) juga 5 gagal, tetapi 2 di antaranya karena kesalahan penyiapan uji (trigger append-only, constraint sumber), sudah diperbaiki di `27dd4f6`.

**KSR-08 — ETag katalog (Sedang, SOLVED)**
- **Penyebab (terbukti):** ETag dihitung dari penanda (versi katalog, id gerakan terakhir), bukan dari isi. Setelah pemulihan ke backup lama, penanda bisa kembali ke nilai yang pernah dilihat browser.
- **Perbaikan:** ETag adalah digest xxh128 dari id outlet dan isi JSON yang dikirim (urutan deterministik). Isi sama → 304; isi berbeda → 200.
- **Verifikasi:** PR #22 run [48739995335](https://github.com/yusufarst/kasir-latansa/actions/runs/48739995335): `gate` hijau, 709 Pest, 175 Playwright.

**KSR-09 — pagar tulis drain (Tinggi, SOLVED)**
- **Penyebab (terbukti):** drain menunggu transaksi selesai, tetapi sesi aplikasi yang tetap terhubung bisa memulai tulisan baru setelahnya.
- **Perbaikan:**
  - drain mencabut `CONNECT` role aplikasi, lalu mengakhiri sesi aplikasi yang tersisa (gagal tertutup `DRAIN_TIMEOUT` bila tidak bisa);
  - dua titik crash baru;
  - hak `CONNECT` dikembalikan saat pemeliharaan selesai. Bila itu gagal, status menjadi ATTENTION dan pemeliharaan tetap aktif.
- **Verifikasi:** run yang sama.

**VS16-B — rentang tanggal (merged #23, run [48740001816](https://github.com/yusufarst/kasir-latansa/actions/runs/48740001816): 727 Pest, 175 Playwright)**
- `DateRange`: preset hari ini, kemarin, 7/30 hari, bulan ini/lalu, kuartal, tahun ini/lalu, dan rentang bebas sampai 366 hari.
- Pembanding periode sebelumnya sampai jam yang sama; pesan galat berbahasa Indonesia.
- Beranda: KPI bruto, diskon, retur; tren per jam, hari atau bulan; kesehatan stok dengan filter yang sama seperti daftar stok.
- Laporan menerima preset yang sama. FT-RPT-03: setiap preset sama dengan Laporan.

**KSR-10 — kolom PIN (Rendah, SOLVED)**
- **Penyebab (terbukti dari kode):** daftar pengguna hanya mengirim `needsPin` untuk peran penyetuju yang *belum* punya PIN, sehingga PIN yang sudah diatur tampil sebagai "—". Sekarang `needsPin` berarti peran itu menyetujui dengan PIN, dan `hasPin` menyatakan apakah PIN sudah diatur.
- **Perbaikan dan uji:** di VS16-D (merged #26), uji AdminUsersTest baru.
- Layar Pengguna sendiri sudah ada (Pengaturan → Pengguna, Owner). Screenshot pemilik untuk REV-09 berasal dari Latansa Jogja.

**KSR-11 — origin preview (Sedang, VERIFYING)**
- **Perbaikan:**
  - middleware `PreviewOrigin` memakai `KASIR_PREVIEW_ORIGIN` yang ditulis skrip devcontainer, bukan header terusan;
  - diabaikan di production;
  - setup devcontainer bisa diulang tanpa menghapus data.
- **Uji:** FT-PREVIEW-01 dan E2E-NAV-01 (setiap menu per peran dibuka di dalam aplikasi tanpa memuat ulang halaman).
- **Bukti:** PR #25 run [48745117092](https://github.com/yusufarst/kasir-latansa/actions/runs/48745117092): `gate` hijau, 749 Pest (termasuk FT-PREVIEW-01 dan ShowcaseSeederTest), 178 Playwright (E2E-NAV-01 lulus untuk ketiga peran di desktop).
- **Kegagalan CI yang diperbaiki di PR:** dua asersi FT-PREVIEW-01 salah (URL tanpa garis miring akhir; host CI `localhost:8000`). E2E-NAV-01 juga sempat habis waktu untuk owner dan admin. Penyebabnya di uji, bukan aplikasi: submenu dalam grup yang tertutup terpotong dan `inert`, jadi Playwright menganggapnya terlihat tetapi tidak bisa diklik. Uji kini membuka grupnya dulu seperti pengguna.
- **Yang tersisa:** Codespace nyata belum dicoba dari sesi ini (tidak ada akses).

**Data demo sintetis (VS16-C, merged #25):** `ShowcaseSeeder` membuat ±70 produk dan riwayat sampai 14 bulan.
- Semua data dibuat lewat layanan domain asli, dengan jam uji.
- Menolak production dan database yang sudah berisi penjualan.
- Uji: `kasir:integrity` lulus pada riwayat 21 hari; menjalankan seeder kedua kali tidak mengubah apa pun.

**Kontrak data Beranda (VS16-D, #26):**
- [DASHBOARD-DATA-CONTRACTS](DASHBOARD-DATA-CONTRACTS.md) dan contoh `contracts/dashboard.example.json`.
- FT-RPT-04 membandingkan props asli dengan contoh. Uji ini langsung menemukan satu selisih: item selisih kas Admin Operasional membawa `total` yang belum ada di contoh. Contoh dan dokumen sudah dilengkapi; kodenya benar.
- Registri kemampuan `BACKEND-CAPABILITY-MATRIX`: 46 layar, 274 aksi, 121 route, 0 celah. *Koreksi 2026-12-12 (KASIR-DEF-001): angka ini tidak memisahkan potongan dan belum memeriksa frontend. Angka sekarang: 278 aksi (276 tampil di frontend, 2 dipotong), 122 route di kontrak (121 terdaftar, 1 dipotong); daftar potongan resmi ada di `contracts/cuts.json`.*

**Logo privat:** tidak disediakan di sesi cloud dan tidak dimasukkan ke repo. Jalur injeksi aman ada di [PREVIEW-GUIDE](PREVIEW-GUIDE.md). Branding **tidak** dinyatakan lulus.

### 3a. VS15 — remediasi akhir dan integritas data

Bukti utama: CI di PR [#18](https://github.com/yusufarst/kasir-latansa/pull/18) (PostgreSQL 18, PHP 8.4; runtime ini tidak tersedia di sesi cloud, jadi CI adalah bukti yang berlaku). Run commit pertama: 693 uji lulus, 2 gagal; keduanya diperbaiki (lihat B/C). Run commit `232c76b`: job `checks` lulus, **702 uji Pest lulus** (9.149 asersi), termasuk semua uji VS15 di bawah. Run akhir PR (commit `6f0716e`, [48461354955](https://github.com/yusufarst/kasir-latansa/actions/runs/48461354955)): `gate` hijau, **703 uji Pest** dan **175 uji Playwright** lulus (25 lewati bersyarat: review visual dan satu cek khusus desktop). PR #18 di-squash-merge ke `main` (`3c63b40`). Di `main` job `checks` lulus lagi (703); job e2e gagal oleh KSR-06 di bawah.

**Bukti uji menangkap perilaku lama:** commit sementara `1774df4` mematikan perlindungan D1 dan A1 (penomoran hanya per id outlet, tanpa catatan impor, tanpa cek impor ulang dan nama ambigu), lalu langsung dikembalikan. Run CI [48457390490](https://github.com/yusufarst/kasir-latansa/actions/runs/48457390490): **10 gagal, 693 lulus**. Gagal sesuai harapan: FT-IMPORT-DUP 5 dari 6 uji fitur dan uji balapan impor (yang tetap lulus: uji constraint database, karena tabelnya tidak dimatikan); FT-NUM-REUSE uji restore outlet dibuat ulang (`LTS2-…-0001` alih-alih `-0003`) dan kedua uji balapan penomoran (yang tetap lulus: pemblokiran register tak terpetakan, logika pemulihan yang tidak dimatikan). Kegagalan ke-10 ternyata uji drain yang rapuh, bukan akibat mutasi: waktu event disimpan per detik (dibulatkan) lalu dibandingkan dengan waktu mikrodetik. Uji itu sekarang membuktikan urutannya dengan isi backup pra-pemulihan (harus memuat nomor yang sedang dialokasikan), bukan dengan jam.

**A1 — nomor terbit ulang setelah pemulihan (Tinggi, SOLVED)**
- **Penyebab (terkonfirmasi dari kode):** penghitung nomor per *id* outlet, padahal nomor dicetak dengan *kode* outlet. Outlet yang dibuat ulang (id baru) dengan kode lama, atau kode yang pindah ke outlet lain, mulai dari 1 lagi.
- **Perbaikan:** tabel `number_floors` per (jenis, kode cetak, tanggal); setiap alokasi mengunci baris lantai kode itu lalu lanjut di atasnya; register penerbitan mencatat kode; rekonsiliasi pemulihan menulis lantai semua kode dan membaca ulang hasilnya (gagal → `NUMBERING_FAILED`); baris register yang tidak bisa dipetakan ke kode → penomoran diblokir (fail closed). Ditemukan dan diperbaiki saat pengerjaan: dua id outlet dengan kode sama sempat bisa sama-sama mendapat nomor 1 (lantai dibaca tanpa kunci).
- **Verifikasi:** FT-NUM-REUSE (outlet dibuat ulang setelah restore → lanjut 0003; register tak terpetakan → diblokir) dan uji balapan 8 alokasi lewat dua id outlet → 8 nomor berbeda. Lulus di CI run pertama.

**B1–B4 — keamanan pindah database dan berkas (Tinggi, SOLVED)**
- **Perbaikan:** perpindahan berkas lewat jurnal (`FileSwap`) yang mencatat setiap rename sebelum dan sesudahnya; berkas live tidak pernah dihapus kecuali pertukaran sudah dikonfirmasi; rollback diverifikasi, dan bila gagal semua artefak disimpan. Database lama selalu disimpan. Identitas database dicek dengan oid `pg_database` dan `system_identity.generation` (baru di setiap restore), bukan hanya instance. `NUMBERING_FAILED` dan `VERIFY_FAILED` punya penanganan nyata. Mode pemeliharaan baru dilepas bila database dan berkas live terbukti yang lama; bila tidak, status `attention` dan worker berikutnya mencoba ulang.
- **Verifikasi:** uji rename kedua gagal, rename kedua dan undo-nya gagal (attention, semua database disimpan, worker berikutnya menyelesaikan), pertukaran berkas gagal di tengah, pertukaran dan rollback-nya gagal (tidak ada berkas terhapus). Lulus di CI; satu uji diperbaiki: database lama sengaja ditutup dari semua koneksi selama status belum terbukti, jadi uji sekarang memeriksa oid dan status tertutupnya alih-alih menyambung.

**C1–C2 — crash worker dan transaksi berjalan (Tinggi, SOLVED)**
- **Perbaikan:** fase pemulihan dicatat atomik (fsync) di berkas kontrol; titik commit `committed`: sebelum titik itu restart membatalkan, sesudahnya restart menyelesaikan (tidak pernah keduanya). Sebelum pindah: pagar penomoran (advisory lock) ditutup dan transaksi `kasir_app`/`kasir_ops` yang masih terbuka ditunggu dalam batas waktu; bila tidak selesai → `DRAIN_TIMEOUT`, data live tidak berubah. Koneksi PHP yang tidak persisten tidak dianggap bukti: sesi yang masih ada diakhiri.
- **Verifikasi:** crash di 11 titik (termasuk sebelum dan sesudah titik commit, restart dua kali), `DRAIN_TIMEOUT` dengan transaksi terbuka, alokasi nomor yang sedang berjalan selesai sebelum pindah dan nomornya tidak terbit ulang, alokasi saat pagar tertutup → `BUSY`. Lulus di CI. Ditemukan saat CI: `kasir:numbering-floor --unblock` membaca variabel path yang belum didefinisikan; diperbaiki.

**D1 — impor ganda (Sedang, SOLVED)**
- **Penyebab (terkonfirmasi dari kode):** baris tanpa kode dan barcode selalu mendapat kode baru, jadi impor ulang menggandakan produk dan stok awal; dua token pratinjau dari satu file bisa sama-sama di-commit.
- **Perbaikan (keputusan pemilik D-11: tolak):** sidik jari isi yang dinormalisasi (`product_imports`, unik di database) ditolak di pratinjau dan di commit; commit impor diserialkan dengan advisory lock lalu diperiksa ulang; baris tanpa kode/barcode yang namanya sudah ada atau berulang di file ditolak dengan nomor baris dan petunjuk. Produk bernama sama dengan kode/barcode berbeda tetap boleh (BR-19).
- **Verifikasi:** FT-IMPORT-DUP (6 uji fitur + 1 uji balapan tiga token pratinjau: tepat satu commit, dua ditolak, stok awal tidak berlipat, satu dokumen dan satu kunci idempoten). Lulus di CI run `232c76b`.

**KSR-02 / E1 — menu chip shift tertutup sendiri (Sedang, SOLVED)**
- **Bukti lama:** 3 run CI VS6 berturut-turut gagal di langkah yang sama (menu chip dibuka di Ringkasan shift tepat setelah sampai lewat tautan menu chip dari layar Kasir, phone), lalu 0 kejadian di ±22 run.
- **Reproduksi VS15:** uji berulang yang baru gagal di run CI [48458558141](https://github.com/yusufarst/kasir-latansa/actions/runs/48458558141) (commit `9d76dac`, phone, putaran 1) dan rekaman event tercetak di log. Urutannya: tautan Ringkasan shift diklik (396: menu mulai menutup, konten masih terpasang untuk animasi tutup); halaman berganti (445); chip ditekan (474); menu terbuka (476); menu tertutup lagi (480) sebelum jari/mouse dilepas (481); konten lama baru dilepas (490).
- **Penyebab (terbukti):** Radix (`dismissable-layer` 1.2.2, `dropdown-menu` 2.2.2) membiarkan konten menu terpasang selama animasi tutup, dan pendengar "tekan di luar menu" tetap aktif sampai konten dilepas. Pemicu menu membuka pada `pointerdown`; tekanan yang sama lalu sampai ke pendengar itu sebagai tekanan di luar menu dan menutupnya. Hanya di phone karena chip di header phone memakai satu menu yang sama lintas halaman; di desktop menu halaman lama ikut hilang bersama halamannya. Ini bug nyata bagi pengguna yang mengetuk chip cepat setelah pindah halaman, bukan hanya artefak uji.
- **Bukti mekanisme lokal:** reproduksi minimal dengan Radix yang sama (Chromium, emulasi phone, animasi tutup diperpanjang): tanpa perbaikan menu tertutup sendiri 10/10, dengan perbaikan 0/10.
- **Perbaikan:** `DropdownMenuContent` tidak menganggap tekanan pada pemicunya sendiri sebagai tekanan di luar menu (pemicu sudah membuka/menutup menu sendiri). Tanpa retry, jeda buatan, atau asersi yang dilemahkan.
- **Verifikasi:** uji deterministik baru (animasi tutup diperpanjang agar tekanan selalu jatuh di jendela itu; phone mengulang urutan yang terekam, desktop menutup dengan Escape) dan uji berulang 12× phone / 4× desktop. Keduanya lulus di phone dan desktop pada run PR [48461354955](https://github.com/yusufarst/kasir-latansa/actions/runs/48461354955) (commit `6f0716e`, `gate` hijau) dan pada run `main` [48463375762](https://github.com/yusufarst/kasir-latansa/actions/runs/48463375762) (commit `3c63b40`), lalu di setiap run berikutnya (head PR #19, `main` `aeacfc6`, head PR #20, head PR #21, `main` `5576913`).

**KSR-06 — stok katalog layar Kasir kembali ke nilai lama (Sedang, SOLVED)**
- **Bukti:** run CI `main` [48463375762](https://github.com/yusufarst/kasir-latansa/actions/runs/48463375762) (commit `3c63b40`, isi kode identik dengan commit PR yang hijau): E2E-POS-05 di phone gagal tepat setelah koreksi stok. Snapshot halaman di log: toast "Stok … dikoreksi" tampil, tetapi kisi katalog kembali "Stok 3 pcs" dan keranjang "Stok tidak cukup (tersedia 3 pcs)", padahal stok di server 10. Uji yang sama juga gagal di run VS15 pertama (`4764557`) dan tidak pernah di log sebelum VS15.
- **Penyebab (terbukti dari kode):** `catalog.index` memuat stok setiap produk, tetapi ETag-nya hanya versi katalog, dan versi itu tidak naik saat stok berubah (penjualan, retur, penerimaan, keluar barang, hitung, koreksi). Setelah koreksi layar memasang stok baru lalu memuat ulang katalog; server menjawab 304 dan browser memakai salinan lama dengan stok lama, yang menimpa stok baru. Bug ini sudah ada sejak katalog dibuat. Uji biasanya lulus hanya karena sempat melihat stok baru sebelum salinan lama masuk; perubahan waktu di VS15 membuat jendela itu lebih sering terlewat. Dampak bagi pengguna: angka stok dan tanda "Stok tidak cukup" di layar Kasir bisa basi sampai katalog berubah. Server tetap menolak penjualan yang melebihi stok (BR-16), jadi data tidak rusak.
- **Perbaikan:** ETag katalog sekarang juga memuat id gerakan stok terakhir (`stock_movements`), dibaca sebelum datanya; setiap perubahan stok mengganti ETag, sementara 304 tetap dipakai bila tidak ada yang berubah.
- **Verifikasi:** FT-PROD-01 diperluas: setelah penerimaan barang (versi katalog tetap), ETag lama mendapat 200 dengan stok baru, dan ETag baru mendapat 304. Kode lama menjawab 304 di langkah itu. Lulus di run PR #19 [48484722277](https://github.com/yusufarst/kasir-latansa/actions/runs/48484722277) (703 Pest, 175 Playwright, E2E-POS-05 di phone dan desktop) dan di run `main` [48486774825](https://github.com/yusufarst/kasir-latansa/actions/runs/48486774825) (`aeacfc6`).

**KSR-07 — race di uji menu akun lewat keyboard (Rendah, SOLVED)**
- **Bukti:** run CI PR handback #20 [48489177228](https://github.com/yusufarst/kasir-latansa/actions/runs/48489177228) (commit `37d59d9`, hanya dokumen; kode identik dengan `main` `aeacfc6` yang hijau): E2E-ROLE-01 di phone, peran admin, menunggu `/settings/profile` sampai batas waktu; halaman ternyata membuka `/settings/pin`. Tidak ada kejadian serupa di log CI yang tersimpan sebelumnya.
- **Penyebab (terbukti):** menu yang dibuka dengan keyboard memfokuskan item pertama, dan Radix (`roving-focus` 1.2.2) memindahkan fokus tombol panah pada giliran berikutnya (`setTimeout`). Uji (sejak VS10) menekan ArrowDown lalu Enter tanpa menunggu, sehingga Enter mengenai item yang kebetulan fokus saat itu: biasanya masih item pertama ("Akun saya", hasil yang diharapkan), kadang sudah item kedua ("PIN persetujuan"). Uji lulus selama ini karena waktu, bukan karena navigasi keyboard benar-benar diperiksa. Pengguna tidak terdampak: manusia tidak bisa menekan dua tombol dalam satu giliran itu.
- **Bukti mekanisme lokal:** Radix yang sama, Chromium, emulasi phone, urutan tombol persis seperti uji: urutan lama memilih item kedua 1/60; urutan baru 0/60.
- **Perbaikan:** uji memastikan item yang fokus setelah menu dibuka (item pertama), setelah ArrowDown (item kedua) dan setelah ArrowUp (item pertama), baru menekan Enter. Asersi bertambah, tanpa retry atau jeda buatan; kode aplikasi tidak berubah.
- **Verifikasi:** run PR [#21](https://github.com/yusufarst/kasir-latansa/pull/21) [48492298487](https://github.com/yusufarst/kasir-latansa/actions/runs/48492298487) (`gate` hijau; 703 Pest, 175 Playwright; E2E-ROLE-01 lulus untuk ketiga peran di phone dan desktop) dan run `main` [48494774125](https://github.com/yusufarst/kasir-latansa/actions/runs/48494774125) (`5576913`).

**F1 — PR rilis ACTION_REQUIRED (Rendah, SOLVED)**
- **Bukti:** run `ci` untuk PR #16 dibuat GitHub (event `pull_request`, aktor `github-actions[bot]`) dan ditahan dengan kesimpulan `action_required`. Komentar workflow dan docs/07 menyatakan PR dari token workflow tidak memicu workflow: keliru.
- **Perbaikan:** komentar dan docs/07 §2 dikoreksi; status `gate` di PR rilis tetap hanya dipasang setelah gate `ci` commit `main` yang dirilis, smoke image, E2E-POS-01 pada image dan push digest lulus, dan kini juga setelah dicek bahwa commit rilis hanya mengubah dua pin deploy. Tidak ada gate yang diganti dengan sukses tanpa syarat; menyetujui run `action_required` tetap boleh (mengulang CI penuh).
- **Verifikasi:** setelah VS15 merged, workflow `release` di `main` `3c63b40` berhenti dengan benar karena gate `ci` merah (KSR-06). Di `aeacfc6` run [48486774913](https://github.com/yusufarst/kasir-latansa/actions/runs/48486774913) lulus: image dibangun, smoke, E2E-POS-01, gate `ci` ditunggu, push digest, PR #16 diperbarui. PR #16 sekarang di commit `726ab4a` ("Release aeacfc6f110b"), hanya mengubah `deploy/Dockerfile` dan `deploy/ops/Dockerfile`, keduanya menunjuk `ghcr.io/yusufarst/kasir-latansa@sha256:251c12e82375a881ff6b16f904c3197c0a7c0a80229cee7066f48955c42e20e9` (tag `sha-aeacfc6f110b…`, label revisi = `aeacfc6`); status `gate`: "ci gate, image smoke and E2E-POS-01 passed on aeacfc6f110b". Migrasi: 15 tertunda, hash `84a4bf8dbe870a495f9a911c547c2e8acb52c9843d6da159c7936a8a89532f1c` (cocok dengan hitungan ulang). Image pra-VS15 (`sha256:11360e18…`) tidak lagi menjadi artefak rilis. Run `ci` buatan bot untuk PR #16 kembali `action_required`, sesuai dokumentasi baru. PR #16 tidak di-merge.
- **Pembaruan setelah KSR-07:** merge #21 memicu workflow rilis lagi. Run [48494774200](https://github.com/yusufarst/kasir-latansa/actions/runs/48494774200) lulus dan memperbarui PR #16 ke `f00ba95` ("Release 5576913b862e"), dengan image `ghcr.io/yusufarst/kasir-latansa@sha256:59977aed3f3692c966d26e3dbbe9989750f1631b9407fb6c8970dc75c74d1b4a` dari `5576913`. Migrasi tetap 15 tertunda dengan hash `84a4bf8dbe870a495f9a911c547c2e8acb52c9843d6da159c7936a8a89532f1c` (tidak berubah). Build `aeacfc6` (`sha256:251c12e8…`) tidak lagi menjadi artefak rilis; dari `aeacfc6` ke `5576913` hanya satu berkas uji yang berubah. PR #16 tetap tidak di-merge.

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

**2026-12-11: pemilik MENOLAK tampilan (VISUAL REJECTED).** Kolom Visual dan Pemilik di bawah adalah catatan historis VS14 dan tidak lagi berlaku sebagai persetujuan. Arah baru: COMMON-STANDARD 1.6.0 §0.1 dan [OWNER-VISUAL-REJECTION](OWNER-VISUAL-REJECTION.md).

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
   - **G1:** SELESAI (workflow rilis memperbarui PR #16 pada 2026-12-11).
   - **G3:** SELESAI (digest PR #16 bisa ditarik dari GHCR tanpa login, 2026-12-12).
2. **Sisa Fase 1 (Coolify UI, sekali duduk, belum dikonfirmasi; boleh ditunda sampai persiapan rilis dan tidak menahan remediasi):** salin `APP_KEY` `kasir-latansa` ke password manager; ganti password Basic Auth `kasir-latansa` dengan password sendiri dan simpan; di `kasir-latansa-ops` → Environment Variables tambahkan `SMOKE_BASIC_AUTH` = `latansa:<password itu>` (runtime saja, bukan build). `TRUSTED_PROXIES` sudah terpasang.
3. **Otorisasi rilis pertama (D-08):** merge PR rilis atau minta agent merge. Lalu bersama operator: buat role database (Anda mengetik kata sandi superuser dan kata sandi migrator; simpan kata sandi migrator di password manager), jalankan `kasir:migrate`, `kasir:install`.
4. **Setelah deploy pertama, di Pengaturan → Backup & Pemulihan:** atur kunci backup (kode pemulihan ditulis di kertas), buat backup sampai VERIFIED, simpan ke drive eksternal dan konfirmasi, jalankan **Uji pemulihan** (G-10).
5. **Sebelum go-live:** uji perangkat nyata HW-01…HW-06 dan validasi UX (G-11), lalu keputusan go-live.
   - **Dari register keputusan 2026-12-13 ([01 §7.1](01-PRODUCT.md#71-decision-register-owner-decisions-2026-12-13)):**
     - Owner mengaktifkan verifikasi dua langkah saat masuk pertama dan menyimpan kode pemulihan di tempat aman (D-10).
     - Nama dan kode outlet saat instalasi (D-02).
     - File produk yang sudah dibersihkan, diserahkan secara privat dan tidak pernah masuk repo (D-07).
     - Bucket S3 kompatibel tier gratis untuk salinan backup di luar server, bila ingin (D-09). Tanpa bucket, peringatan "belum ada salinan luar" tetap tampil.
   - **Validasi profesional:**
     - Akuntan memastikan perlakuan pembukuan baris koreksi nilai stok REVALUE (KASIR-DEF-005 opsi A) sebelum dipakai untuk pajak.
     - Bila usaha menjadi PKP, konsultan pajak menentukan perlakuan PPN sebelum baris pajak dibangun (D-03).
6. Saran keamanan: batasi Hostinger Connector di sesi coding (connector membuka operasi destruktif VPS). Sesi koordinator deployment hanya memakai operasi tulis dalam fase yang Anda otorisasi (COMMON-STANDARD §0.2 butir 7), tanpa operasi destruktif.

## 8. Rilis dan gate

Catatan rilis: `docs/RELEASE-NOTES.md`. Digest image dan hasil smoke dicantumkan di PR rilis.

**Rilis berikutnya (2026-12-17): PR [#52](https://github.com/yusufarst/kasir-latansa/pull/52) "Release a0e1f7170d15", belum di-merge.**

- Production saat ini: image `sha256:7a33d549…` dengan label revisi `fc45596` (rilis #16).
- Sumber rilis: `main` `a0e1f7170d15b7ae94ef9af33e0e7893e813772c`. Image: `ghcr.io/yusufarst/kasir-latansa@sha256:0115feaf404e2b003d5047e4c07c771ebf44dd3e5a0ea0778a2113a396aebb32`, dan label revisinya sama dengan SHA sumber. `deploy/Dockerfile` dan `deploy/ops/Dockerfile` mengunci digest ini; tidak ada file lain yang berubah terhadap `main`.
- Migrasi: **tidak ada** (daftar migrasi `fc45596` dan `a0e1f71` identik).
- Isi sejak `fc45596`:
  - #49 PREACC-KSR-01/02;
  - #50 Symfony 8.2.2 (KSR-16);
  - #51 Guzzle 8.8.1 (KSR-17);
  - #53 body PR rilis (KSR-18);
  - dokumen #48.
- Gate di `a0e1f71`:
  - CI run [49961918105](https://github.com/yusufarst/kasir-latansa/actions/runs/49961918105) hijau: Pest 845, `composer audit` dan `npm audit` bersih;
  - rilis run [49961918067](https://github.com/yusufarst/kasir-latansa/actions/runs/49961918067) hijau: smoke image dan E2E-POS-01 pada image;
  - status `gate` di commit rilis `dee7250` sukses.
- Merge PR ini berarti deploy production dan hanya boleh dilakukan atas otorisasi pemilik (D-08), setelah pengecekan docs/07 §5.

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
| G-09 tanpa port database publik, limit, Concurrent builds = 1 | Disiapkan (2026-12-11): Concurrent builds = 1, firewall hanya 22/80/443, `kasir-db` tanpa port publik, limit di ketiga container. Diverifikasi ulang setelah deploy pertama | docs/07 §3, STATUS §3c |
| G-10 backup < 26 jam, uji pemulihan | Menunggu deploy | Pemilik di Backup & Pemulihan |
| G-11 perangkat nyata, UXV, performa | Menunggu pemilik | docs/06 §6–§7 |
| G-12 PR rilis hanya atas otorisasi pemilik | Dijaga | Agent tidak me-merge PR rilis |

## 9. Pertanyaan untuk review kedua

1. **KSR-02:** penyebabnya terekam di CI VS15 (§3a): tekanan pada pemicu saat konten menu lama masih dalam animasi tutup. Apakah perbaikan di `DropdownMenuContent` (tekanan pada pemicu menu itu sendiri tidak dianggap di luar menu) aman untuk semua pemakaian menu di aplikasi, atau lebih baik diperbaiki di tingkat pemicu?
2. **Backup:** apakah enkripsi libsodium (Argon2id dari kode 120-bit → X25519, `crypto_box_seal` untuk kunci berkas, secretstream XChaCha20-Poly1305 per 1 MiB dengan hash header sebagai additional data) cukup, dibanding memakai `age`?
3. **Pemulihan:** apakah cutover dengan `ALTER DATABASE … RENAME` (database lama disimpan) aman bagi koneksi PHP-FPM yang masih terbuka?

## 10. Riwayat isu yang selesai

| ID | Selesai | Ringkasan | Bukti |
|---|---|---|---|
| KSR-04 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Uji Beranda membaca halaman sebelum `goBack` selesai; uji "kemarin kosong" gagal lewat tengah malam | CI PR #10 hijau (e2e phone + desktop) |
| KSR-03 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Kas seharusnya shift OPEN milik pemirsa sendiri terlihat di Beranda dan Laporan (BR-09) | Uji Pest baru, CI PR #10 hijau |
| KSR-01 | VS9 ([#10](https://github.com/yusufarst/kasir-latansa/pull/10)) | Karakter awal scan hilang: jeda diukur dengan waktu handler (aplikasi) dan `keyboard.type` menunggu halaman (alat uji). Diperbaiki dengan `event.timeStamp`, listener di layout effect, dan burst lewat DevTools protocol | Probe 7/15 → 0/15 di CPU 4× dan 8×; CI PR #10 hijau |
| KSR-00 | VS8 ([#9](https://github.com/yusufarst/kasir-latansa/pull/9)) | Uji balapan `IssueCountRaceTest` bergantung pada urutan hasil `countBy` | CI PR #9 hijau |
