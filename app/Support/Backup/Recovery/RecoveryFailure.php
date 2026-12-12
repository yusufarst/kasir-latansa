<?php

namespace App\Support\Backup\Recovery;

/**
 * A recovery step that cannot go on. The reason code is stored on the request; the message is for the
 * Owner in Indonesian and the detail is a short sanitized line for the operator. Neither holds a
 * secret.
 */
final class RecoveryFailure extends \RuntimeException
{
    public const CODE_INVALID = 'CODE_INVALID';

    public const PACKAGE_INVALID = 'PACKAGE_INVALID';

    public const SOURCE_MISSING = 'SOURCE_MISSING';

    public const SCHEMA_NEWER = 'SCHEMA_NEWER';

    public const INSTANCE_MISMATCH = 'INSTANCE_MISMATCH';

    public const DISK_LOW = 'DISK_LOW';

    public const LOCK_TIMEOUT = 'LOCK_TIMEOUT';

    public const WORKER_RESTART = 'WORKER_RESTART';

    public const DRAIN_TIMEOUT = 'DRAIN_TIMEOUT';

    public const PRE_BACKUP_FAILED = 'PRE_BACKUP_FAILED';

    public const RESTORE_FAILED = 'RESTORE_FAILED';

    public const VALIDATION_FAILED = 'VALIDATION_FAILED';

    public const NUMBERING_FAILED = 'NUMBERING_FAILED';

    public const SWITCH_FAILED = 'SWITCH_FAILED';

    public const VERIFY_FAILED = 'VERIFY_FAILED';

    public const ORIGIN_UNCONFIRMED = 'ORIGIN_UNCONFIRMED';

    public const SCRIPT_REFUSED = 'SCRIPT_REFUSED';

    public const UNEXPECTED = 'UNEXPECTED';

    private const MESSAGES = [
        self::CODE_INVALID => 'Kode pemulihan tidak cocok dengan kunci backup.',
        self::SOURCE_MISSING => 'Berkas backup sudah tidak ada di server. Pilih backup lain atau unggah ulang.',
        self::SCHEMA_NEWER => 'Backup ini dibuat oleh versi aplikasi yang lebih baru dan tidak bisa dipulihkan di versi ini.',
        self::INSTANCE_MISMATCH => 'Backup ini milik instalasi lain. Pemulihan hanya diizinkan di instalasi baru yang belum punya penjualan.',
        self::DISK_LOW => 'Ruang disk server tidak cukup untuk proses ini.',
        self::LOCK_TIMEOUT => 'Backup atau pemulihan lain sedang berjalan. Coba lagi setelah selesai.',
        self::WORKER_RESTART => 'Pekerja backup dimulai ulang saat permintaan ini berjalan. Mulai lagi dari awal.',
        self::DRAIN_TIMEOUT => 'Masih ada transaksi yang sedang berjalan, jadi pemulihan tidak dimulai. Data lama tidak berubah. Coba lagi sebentar lagi.',
        self::PRE_BACKUP_FAILED => 'Backup sebelum pemulihan gagal, jadi pemulihan tidak dimulai. Data lama tidak berubah.',
        self::RESTORE_FAILED => 'Memulihkan ke database sementara gagal. Data lama tidak berubah.',
        self::VALIDATION_FAILED => 'Hasil pemulihan tidak lolos pemeriksaan. Data lama tidak berubah.',
        self::NUMBERING_FAILED => 'Penyesuaian penomoran gagal. Data lama tidak berubah.',
        self::SWITCH_FAILED => 'Penggantian data gagal dan dibatalkan. Data lama tetap dipakai.',
        self::VERIFY_FAILED => 'Pemeriksaan data baru gagal dan penggantian dibatalkan. Data lama tetap dipakai.',
        self::ORIGIN_UNCONFIRMED => 'Backup ini tidak bertanda tangan instalasi ini dan asalnya belum dikonfirmasi Owner. Data lama tidak berubah.',
        self::SCRIPT_REFUSED => 'Isi database di backup ini memuat perintah yang tidak diizinkan, jadi tidak dipulihkan. Data lama tidak berubah.',
        self::UNEXPECTED => 'Pemulihan berhenti karena kesalahan tak terduga. Data lama tidak berubah.',
    ];

    public function __construct(public readonly string $reason, public readonly string $detail = '', ?string $message = null)
    {
        parent::__construct($message ?? (self::MESSAGES[$reason] ?? self::MESSAGES[self::UNEXPECTED]));
    }

    public static function message(?string $reason): string
    {
        return self::MESSAGES[(string) $reason] ?? self::MESSAGES[self::UNEXPECTED];
    }

    /** What the Owner reads: a package problem carries its own Indonesian reason in the detail. */
    public static function display(?string $reason, ?string $detail): string
    {
        return $reason === self::PACKAGE_INVALID && $detail !== null && $detail !== '' ? $detail : self::message($reason);
    }
}
