# Dasbor remediasi audit — Kasir Latansa dan Latansa Jogja

Dasbor gabungan milik koordinator pusat (sesi KASIR LATANSA Autonomous) sesuai directive pemilik 2026-12-12 "backend completeness first" ([COMMON-STANDARD §0.2](../COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) butir 2 dan 8). Repo ini publik, jadi dasbor hanya memuat ID audit opak, prioritas dan status. Judul, bukti dan detail temuan disimpan privat di luar Git. Penulis implementasi memperbarui status lewat PR-nya; koordinator memelihara dasbor ini.

**Terakhir diperbarui:** 2026-12-12 (rekonsiliasi awal)

## 1. Ringkasan

| Butir | Nilai |
|---|---|
| Temuan unik audit fase 2 | 105 (Kasir 44, Jogja 56, bersama 5) |
| Baseline audit | Kasir `6296c50`, Jogja `e38d74f` |
| Direkonsiliasi terhadap | Kasir `9009988`, Jogja `c682cc0` (sejak baseline hanya dokumen serta berkas smoke/pipeline rilis Kasir yang berubah; tidak ada temuan yang tertutup oleh perubahan itu) |
| Direkonsiliasi | 105 / 105 |
| Klasifikasi | Perbaikan wajib 52; kebutuhan wajib 18; keputusan pemilik 11; opsional 23; positif palsu 1 |
| Selesai (SOLVED dengan bukti) | 1 (positif palsu) |
| Kasir: terbuka termasuk bersama | 48; P0 19, P1 13, P2 16; P0 selesai 0/19, P1 selesai 0/13 |
| Jogja: terbuka termasuk bersama | 61; P0 12, P1 23 (termasuk 10 kebutuhan yang ditarik pemilik), P2 26; P0 selesai 0/12, P1 selesai 0/23 |
| Sepuluh kebutuhan Jogja yang sebelumnya ditunda | 0/10 selesai: JOGJA-GAP-001, JOGJA-GAP-002, JOGJA-GAP-004, JOGJA-GAP-005, JOGJA-GAP-010, JOGJA-GAP-011, JOGJA-GAP-012, JOGJA-GAP-017, JOGJA-GAP-021, JOGJA-GAP-034 |
| Uji regresi audit | 0 dari semua item wajib; tiap perbaikan membawa uji regresi dan uji reproduksi yang dibalik |
| Kesiapan verifikasi ulang independen | BELUM: menunggu P0 dan P1 kedua aplikasi |
| Backend Completeness Gate | Kasir **TIDAK LULUS**; Jogja **TIDAK LULUS** |
| Kesiapan production | **NO-GO** kedua aplikasi. Infrastruktur Fase 1 tetap siap; INF-04 VERIFYING; G-07 belum lulus |

## 2. Penulis dan kepemilikan

| Repo | Penulis implementasi tunggal | Lainnya |
|---|---|---|
| kasir-latansa | Sesi cloud "Kasir Latansa: autonomous build VS0–VS13" | Koordinator menulis hanya COMMON-STANDARD.md dan dasbor ini |
| latansajogja | Sesi cloud "Latansa Jogja build S1–S15" | Sesi lokal "LATANSA JOGJA Autonomous" melepas kunci tulis 2026-12-12 dan hanya mereview read-only |

Verifikasi ulang independen: Claude Duet, read-only, setelah P0 dan P1 selesai. Deploy tetap berurutan (Kasir lalu Jogja) dan butuh otorisasi pemilik terpisah.

## 3. Keputusan pemilik yang dibutuhkan

Item berikut tidak diimplementasikan sampai pemilik memutuskan; default build tetap berlaku:
- Kasir: KASIR-GAP-007, KASIR-GAP-008 (D-02…D-10, A-7), KASIR-GAP-009, dan perlakuan akuntansi nilai persediaan tertinggal pada KASIR-DEF-005.
- Jogja: JOGJA-GAP-003, JOGJA-GAP-007, JOGJA-GAP-015, JOGJA-GAP-023, JOGJA-GAP-024, JOGJA-GAP-025, JOGJA-DEF-011, JOGJA-GAP-035, konfirmasi konsultan pajak Q-04, basis nilai proyek BR-61/BR-90 (default build: subtotal/DPP), dan kunci klien setelah tagihan final (JOGJA-GAP-014, default build: dikunci sesuai BR-10).
- Opsional (dikerjakan hanya bila pemilik meminta): lihat kelompok "Opsional" di §4.

## 4. Daftar temuan (ID opak)

| ID | Aplikasi | Prioritas | Kelompok | Status |
|---|---|---|---|---|
| COMMON-GAP-002 | Bersama | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-001 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-002 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-003 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-004 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-005 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-006 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-DEF-010 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-GAP-033 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-NEW-01 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-NEW-02 | Jogja | P0 | Perbaikan wajib | OPEN |
| JOGJA-NEW-03 | Jogja | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-001 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-002 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-003 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-004 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-005 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-006 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-DEF-008 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-GAP-001 | Kasir | P0 | Kebutuhan wajib | OPEN |
| KASIR-GAP-002 | Kasir | P0 | Kebutuhan wajib | OPEN |
| KASIR-GAP-003 | Kasir | P0 | Kebutuhan wajib | OPEN |
| KASIR-GAP-004 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-GAP-005 | Kasir | P0 | Kebutuhan wajib | OPEN |
| KASIR-GAP-008 | Kasir | P0 | Keputusan pemilik | BLOCKED |
| KASIR-GAP-010 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-GAP-014 | Kasir | P0 | Kebutuhan wajib | OPEN |
| KASIR-NEW-01 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-NEW-02 | Kasir | P0 | Perbaikan wajib | OPEN |
| KASIR-NEW-05 | Kasir | P0 | Perbaikan wajib | OPEN |
| COMMON-DEF-001 | Bersama | P1 | Perbaikan wajib (koordinator) | FIXING |
| COMMON-GAP-001 | Bersama | P1 | Perbaikan wajib | OPEN |
| JOGJA-DEF-007 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-DEF-011 | Jogja | P1 | Keputusan pemilik | BLOCKED |
| JOGJA-DEF-013 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-DEF-015 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-GAP-001 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-002 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-004 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-005 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-006 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-GAP-010 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-011 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-012 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-014 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-GAP-017 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-021 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-030 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-GAP-032 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-GAP-034 | Jogja | P1 (ditarik pemilik) | Kebutuhan wajib | OPEN |
| JOGJA-GAP-036 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-NEW-04 | Jogja | P1 | Perbaikan wajib | OPEN |
| JOGJA-NEW-05 | Jogja | P1 | Perbaikan wajib | OPEN |
| KASIR-DEF-007 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-DEF-010 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-DEF-011 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-GAP-011 | Kasir | P1 | Kebutuhan wajib | OPEN |
| KASIR-GAP-020 | Kasir | P1 | Kebutuhan wajib | OPEN |
| KASIR-GAP-023 | Kasir | P1 | Kebutuhan wajib | OPEN |
| KASIR-NEW-03 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-NEW-04 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-NEW-06 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-NEW-07 | Kasir | P1 | Perbaikan wajib | OPEN |
| KASIR-NEW-08 | Kasir | P1 | Perbaikan wajib | OPEN |
| COMMON-GAP-003 | Bersama | P2 | Opsional (menunggu pemilik) | OPEN |
| COMMON-GAP-004 | Bersama | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-DEF-008 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-DEF-009 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-DEF-012 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-DEF-014 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-GAP-003 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-007 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-008 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-009 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-GAP-013 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-015 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-016 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-018 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-019 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-020 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-022 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-023 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-024 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-025 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| JOGJA-GAP-026 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-027 | Jogja | P2 | Perbaikan wajib | OPEN |
| JOGJA-GAP-028 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-029 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-031 | Jogja | P2 | Opsional (menunggu pemilik) | OPEN |
| JOGJA-GAP-035 | Jogja | P2 | Keputusan pemilik | BLOCKED |
| KASIR-DEF-009 | Kasir | P2 | Perbaikan wajib | OPEN |
| KASIR-GAP-006 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-007 | Kasir | P2 | Keputusan pemilik | BLOCKED |
| KASIR-GAP-009 | Kasir | P2 | Keputusan pemilik | BLOCKED |
| KASIR-GAP-012 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-013 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-015 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-016 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-017 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-018 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-019 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-021 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-GAP-022 | Kasir | P2 | Perbaikan wajib | OPEN |
| KASIR-GAP-024 | Kasir | P2 | Opsional (menunggu pemilik) | OPEN |
| KASIR-DEF-012 | Kasir | — | Ditutup (positif palsu) | SOLVED |
