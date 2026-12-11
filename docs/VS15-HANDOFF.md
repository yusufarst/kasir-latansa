# VS15 — Final Remediation & Data Integrity: serah terima

Dokumen koordinasi lintas akun untuk VS15. Kanal koordinasi: issue [#17](https://github.com/yusufarst/kasir-latansa/issues/17). Catatan teknis lengkap tetap di [08-EXECUTION.md §8](08-EXECUTION.md#8-progress-log); status untuk pemilik di [STATUS.md](STATUS.md).

## 1. Kepemilikan dan batas

| Butir | Pemegang |
|---|---|
| Implementasi VS15 | Eksekutor akun Aurra Beauty, eksklusif sampai handback (§6) |
| Eksekutor Kasir sebelumnya (akun yusufarst) | Berhenti mengimplementasi; worktree bersih; Latansa Jogja sudah diberi tahu |
| Latansa Jogja | Akun yusufarst, mandiri; VS15 tidak menyentuh repository itu |
| Deployment, server, database production | Tidak termasuk VS15. Setelah handback: akun yusufarst, atas otorisasi pemilik |

Aturan koordinasi: [CLAUDE.md](../CLAUDE.md) "Cross-account coordination".

## 2. Penahanan deployment

- PR rilis [#16](https://github.com/yusufarst/kasir-latansa/pull/16) (image `61807d0`, sebelum VS15) **tidak di-merge**. Setelah VS15 merged, workflow `release` memperbarui PR rilis dari commit `main` yang baru.
- Tidak ada akses database production, Hostinger, Coolify, VPS atau secret production. Tidak ada deploy.

## 3. Baseline

| Butir | Nilai |
|---|---|
| `main` awal | `61807d0458a88f18ad6ea669dc230427d7aa0b46` (VS14, #15) |
| Branch kerja | `vs15-final-remediation` |
| Verifikasi runtime | GitHub Actions (PHP 8.4, PostgreSQL 18). Runtime cloud sesi ini hanya punya PHP 8.3 dan klien PostgreSQL 16 |

## 4. Lingkup dan kriteria penerimaan

| ID | Temuan preflight | Kriteria selesai |
|---|---|---|
| A1 | Nomor dokumen bisa terulang setelah pemulihan bila outlet dibuat ulang dengan kode yang sama | FT-NUM-REUSE: tidak ada nomor tercetak yang terbit dua kali setelah pemulihan, pembuatan ulang outlet, penerbitan bersamaan atau backup basi; bukti yang tidak lengkap memblokir penomoran |
| B1 | Pertukaran berkas yang gagal dua kali dapat menghapus berkas live | Berkas live tidak pernah dihapus bila pengembalian tidak terbukti; jurnal perpindahan berkas yang tahan crash |
| B2 | Rename database kedua dan pembatalannya gagal tanpa pembatalan otomatis | Diuji; pembatalan dicoba ulang; database sebelumnya tetap bisa dipulihkan; status operator jujur |
| B3 | `NUMBERING_FAILED` tidak pernah dipakai | Dilempar dan diuji |
| B4 | `VERIFY_FAILED` belum diuji; identitas tidak membuktikan generasi restore | Penanda generasi restore diverifikasi; diuji |
| C1 | Restart worker dapat membatalkan pemulihan yang sudah selesai | Fase tercatat permanen; pemulihan yang sudah commit tidak pernah dibatalkan; diuji di setiap fase |
| C2 | Tidak ada drain transaksi sebelum switch | Drain terbatas waktu; rekonsiliasi register setelah penulisan berhenti; diuji |
| D1 | Impor ulang tanpa kode membuat produk ganda dan stok berlipat | FT-IMPORT-DUP, termasuk impor bersamaan; baris ambigu ditolak dengan nomor baris |
| E1 | KSR-02 menu chip shift phone tertutup sendiri | Instrumentasi, perbaikan berbasis bukti, run phone berulang; bila tidak terbukti tetap OPEN |
| F1 | PR rilis buatan bot ACTION_REQUIRED; komentar workflow keliru | Dokumentasi benar; verifikasi rilis tetap setara; PR rilis diperbarui dari `main` baru |

Seluruh suite regresi, migrasi dari kosong dan dari database yang ada, kompatibilitas paket backup lama, CI penuh, Gitleaks, image smoke dan workflow rilis wajib hijau.

## 5. Hasil akhir (handback 2026-12-10)

**VS15: PASS pada tingkat kode dan CI.** Produksi tetap **NO-GO** (lihat bawah). CI hijau tidak membuktikan kesiapan operasional production.

### 5.1 Temuan

| ID | Status | Bukti utama |
|---|---|---|
| A1 | SOLVED | FT-NUM-REUSE (restore, outlet dibuat ulang, kode pindah, balapan 8 alokasi, register tak terpetakan → diblokir) |
| B1–B4 | SOLVED | FT-RECOVERY-02 diperluas: rename kedua gagal, undo gagal, pertukaran berkas dan rollback gagal, `NUMBERING_FAILED`, `VERIFY_FAILED` (generasi restore) |
| C1–C2 | SOLVED | Crash dan restart di setiap fase penting, `DRAIN_TIMEOUT`, alokasi yang sedang berjalan saat drain (dibuktikan lewat isi backup pra-pemulihan) |
| D1 | SOLVED | FT-IMPORT-DUP (6 uji fitur) dan uji balapan tiga token pratinjau |
| E1 / KSR-02 | SOLVED | Tereproduksi di CI dengan rekaman event; penyebab terbukti; perbaikan di `components/ui/dropdown-menu.tsx`; uji deterministik dan uji berulang lulus di setiap run sejak perbaikan (head PR #18, `main` `3c63b40`, head PR #19, `main` `aeacfc6`, head PR #20, head PR #21, `main` `5576913`) |
| F1 | SOLVED | Dokumentasi diperbaiki; cek pin deploy; workflow rilis memperbarui PR #16 dari `main` baru (§5.3) |
| KSR-06 (baru) | SOLVED | ETag katalog tidak ikut perubahan stok, sehingga stok di layar Kasir bisa basi setelah koreksi. Tersingkap oleh E2E-POS-05 di `main` setelah #18. Diperbaiki di #19 dan FT-PROD-01 diperluas |
| KSR-07 (baru) | SOLVED | Race di uji E2E-ROLE-01 (menu akun lewat keyboard), bukan di aplikasi: uji menekan ArrowDown lalu Enter tanpa menunggu, sementara Radix memindahkan fokus tombol panah lewat `setTimeout`. Tersingkap di CI PR handback #20. Diperbaiki di #21: uji menunggu fokus di setiap langkah (reproduksi lokal 1/60 → 0/60) |

Rincian, penyebab dan perbaikan setiap temuan: [STATUS.md §3a](STATUS.md).

### 5.2 Bukti CI

| Run | Commit | Hasil |
|---|---|---|
| [48457390490](https://github.com/yusufarst/kasir-latansa/actions/runs/48457390490) | `1774df4` (sementara, dikembalikan) | Bukti perilaku lama: perlindungan D1 dan A1 dimatikan, 10 gagal, 693 lulus |
| [48461354955](https://github.com/yusufarst/kasir-latansa/actions/runs/48461354955) | `6f0716e` (head PR #18) | `gate` hijau; Pest 703, Playwright 175 (25 lewati bersyarat) |
| [48463375762](https://github.com/yusufarst/kasir-latansa/actions/runs/48463375762) | `3c63b40` (`main`, #18) | `checks` hijau; e2e merah di E2E-POS-05 (KSR-06); rilis menolak membangun |
| [48484722277](https://github.com/yusufarst/kasir-latansa/actions/runs/48484722277) | `b735544` (head PR #19) | `gate` hijau; Pest 703, Playwright 175 |
| [48486774825](https://github.com/yusufarst/kasir-latansa/actions/runs/48486774825) | `aeacfc6` (`main`, #19) | `gate` hijau |
| [48486774913](https://github.com/yusufarst/kasir-latansa/actions/runs/48486774913) | `aeacfc6` | `release` hijau: build image, smoke (PostgreSQL 18, migrasi dari kosong, `/up`, `/version`, `kasir:integrity`), E2E-POS-01 pada image, push digest, PR rilis diperbarui (artefak ini kemudian diganti oleh build `5576913`) |
| [48489177228](https://github.com/yusufarst/kasir-latansa/actions/runs/48489177228) | `37d59d9` (head PR #20, hanya dokumen) | `checks` hijau; e2e merah di E2E-ROLE-01 phone, admin (KSR-07, race di uji) |
| [48492298487](https://github.com/yusufarst/kasir-latansa/actions/runs/48492298487) | `bcdb2a5` (head PR #21) | `gate` hijau; Pest 703, Playwright 175; E2E-ROLE-01 lulus di phone dan desktop |
| [48494774125](https://github.com/yusufarst/kasir-latansa/actions/runs/48494774125) | `5576913` (`main`, #21) | `gate` hijau; Pest 703, Playwright 175; E2E-ROLE-01 dan KSR-02 lulus di phone dan desktop |
| [48494774200](https://github.com/yusufarst/kasir-latansa/actions/runs/48494774200) | `5576913` | `release` hijau: build image, smoke, E2E-POS-01 pada image, push digest, PR rilis diperbarui |

Gitleaks dijalankan sebelum setiap push dan di job `secrets` setiap run.

### 5.3 Artefak rilis

- PR rilis [#16](https://github.com/yusufarst/kasir-latansa/pull/16) sekarang di `f00ba95` ("Release 5576913b862e"). Commit itu hanya mengubah `deploy/Dockerfile` dan `deploy/ops/Dockerfile`.
- Image web dan worker ops: `ghcr.io/yusufarst/kasir-latansa@sha256:59977aed3f3692c966d26e3dbbe9989750f1631b9407fb6c8970dc75c74d1b4a`, dibangun dari `5576913` (label revisi dan tag `sha-5576913b862e…`).
- Status `gate` di PR #16: "ci gate, image smoke and E2E-POS-01 passed on 5576913b862e".
- Build `aeacfc6` (`sha256:251c12e8…`, PR #16 di `726ab4a`) dan image pra-VS15 (`sha256:11360e18…`, `61807d0`) tidak lagi menjadi artefak rilis. Dari `aeacfc6` ke `5576913` hanya satu berkas uji yang berubah (`tests/e2e/role.spec.ts`, KSR-07); kode aplikasi, migrasi dan konfigurasi deploy sama.
- Run `ci` buatan bot untuk PR #16 berstatus `action_required`. Ini perilaku GitHub untuk PR yang dibuat token workflow ([07 §2](07-DEPLOYMENT.md)). Menyetujuinya boleh; menandainya sukses secara manual tidak boleh.
- **PR #16 tidak di-merge oleh VS15.** Merge berarti deploy production dan hanya atas otorisasi pemilik (D-08).

### 5.4 Dampak migrasi

- Satu migrasi aditif baru: `2026_12_10_000100_create_vs15_integrity_tables`. Isinya:
  - tabel `number_floors`, diisi dari `document_sequences` per kode outlet;
  - tabel `product_imports`;
  - kolom `system_identity.generation` (uuid, default acak).
- Tidak ada data yang diubah atau dihapus. Migrasi pada database berisi dibuktikan oleh uji pemulihan paket buatan skema pra-VS15.
- PR rilis kini mencantumkan **15 migrasi tertunda, hash `84a4bf8dbe870a495f9a911c547c2e8acb52c9843d6da159c7936a8a89532f1c`** (sebelumnya 14, `f7de6e06…`). Hash ini dihitung ulang dan cocok.
- Migrasi production butuh otorisasi migrasi terpisah dari pemilik dan langkah `kasir:migrate --expect` di [07 §5](07-DEPLOYMENT.md) / [09 §5](09-DATA-PROTECTION.md).

### 5.5 Risiko tersisa

1. **Production belum diverifikasi sama sekali.** Masih tertunda: setup server, otorisasi rilis dan migrasi, backup production pertama dan salinan eksternal, Uji pemulihan di production (G-10), serta uji perangkat dan UX (HW-01…HW-06, UXV, G-11).
2. Perbaikan KSR-02 diverifikasi di Chromium dengan emulasi phone di CI, belum di perangkat nyata.
3. Pemulihan diuji dengan fault injection pada PostgreSQL 18 sekali pakai, bukan pada server production.
4. Penomoran gagal tertutup: register yang tidak lengkap atau tak terpetakan memblokir penomoran sampai operator menaikkan lantai dari bukti kertas (`kasir:numbering-floor`, [09 §8](09-DATA-PROTECTION.md)).
5. Impor (D-11): baris tanpa kode/barcode yang namanya sudah ada atau berulang ditolak. Pengguna harus mengisi kode/barcode atau menghapus baris itu.
6. Pertanyaan review kedua ada di [STATUS.md §9](STATUS.md).

### 5.6 Model

- Lead: `claude-opus-5-5` (dibaca dari metadata sesi; sesi berjalan pada effort `xhigh` sesuai pengaturan sesi, tidak diubah oleh agent).
- Tidak ada worker atau subagent yang dipakai. Semua logika kritis dikerjakan langsung oleh lead.

## 6. Syarat handback ke yusufarst (terpenuhi 2026-12-10)

1. PR implementasi VS15 merged ke `main` dengan `gate` hijau: #18, lalu lanjutan #19 dan perbaikan uji #21 (KSR-07). CI `main` hijau di `5576913`.
2. Dokumen ini, STATUS dan 08 §8 di `main` memuat hasil akhir, bukti CI, dampak migrasi, risiko tersisa, digest image dan hash migrasi PR rilis yang baru.
3. Komentar akhir di issue #17 menautkan dokumen ini di `main`, dikirim setelah PR handback merged.
4. Setelah handback eksekutor Aurra Beauty berhenti mengimplementasi Kasir dan tidak memulai deployment.

Produksi tetap **NO-GO** sampai review kedua independen, persiapan server, otorisasi pemilik, verifikasi backup production dan uji perangkat/UX selesai.

## 7. VS16 — otorisasi sementara setelah reset pemilik (2026-12-11)

Pemilik mengotorisasi lanjutan **backend saja** yang sementara dan eksklusif oleh eksekutor Aurra Beauty. Eksekutor yusufarst siaga. Aktivasi tercatat di issue #17 (2026-12-11).

- **Lingkup:**
  - perbaikan kebenaran data (KSR-08, KSR-09);
  - rentang tanggal Beranda dan Laporan;
  - kontrak data Beranda;
  - keandalan preview dan data demo sintetis;
  - registri kemampuan;
  - dokumen handoff untuk overhaul frontend light mode oleh Antigravity.
- **Di luar lingkup:**
  - redesain visual;
  - merge PR rilis #16;
  - deployment dan perubahan server;
  - akses database production;
  - repository Latansa Jogja.
- **Hasil:**
  - PR #22, #23, #24, #25 dan #26;
  - ringkasan di `docs/STATUS.md` §3b dan 08 §8;
  - titik awal Antigravity: `docs/ANTIGRAVITY-FRONTEND-HANDOFF.md`.
- **Selesai bila:**
  - semua PR VS16 merged dengan `gate` hijau;
  - komentar checkpoint akhir di issue #17 memuat versi dan SHA-256 COMMON-STANDARD 1.6.0.

  Setelah itu eksekutor Aurra Beauty kembali berhenti mengimplementasi Kasir. Koordinasi deployment kembali ke eksekutor yusufarst.

Produksi tetap **NO-GO**: tampilan ditolak pemilik, rilis butuh otorisasi pemilik.
