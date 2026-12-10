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

## 5. Kemajuan

Lihat issue #17 dan [STATUS.md](STATUS.md).

## 6. Syarat handback ke yusufarst

1. PR implementasi VS15 merged ke `main` dengan `gate` hijau.
2. Dokumen ini, STATUS dan 08 §8 di `main` memuat hasil akhir, bukti CI, dampak migrasi, risiko tersisa, digest image dan hash migrasi PR rilis yang baru.
3. Komentar akhir di issue #17 menautkan dokumen ini di `main`.
4. Setelah handback eksekutor Aurra Beauty berhenti mengimplementasi Kasir dan tidak memulai deployment.

Produksi tetap **NO-GO** sampai review kedua independen, persiapan server, otorisasi pemilik, verifikasi backup production dan uji perangkat/UX selesai.
