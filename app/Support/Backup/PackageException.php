<?php

namespace App\Support\Backup;

/** A package that cannot be trusted or used. The reason code is shown to the Owner in Indonesian. */
final class PackageException extends \RuntimeException
{
    public const FORMAT = 'FORMAT';

    public const APP_MISMATCH = 'APP_MISMATCH';

    public const KEY_MISMATCH = 'KEY_MISMATCH';

    public const TAMPERED = 'TAMPERED';

    public const TRUNCATED = 'TRUNCATED';

    public const UNSAFE_MEMBER = 'UNSAFE_MEMBER';

    public const TOO_LARGE = 'TOO_LARGE';

    public const CHECKSUM = 'CHECKSUM';

    public const MESSAGES = [
        self::FORMAT => 'Berkas ini bukan backup Kasir Latansa atau formatnya tidak dikenal.',
        self::APP_MISMATCH => 'Backup ini milik aplikasi lain dan tidak bisa dipulihkan di sini.',
        self::KEY_MISMATCH => 'Kode pemulihan tidak cocok dengan kunci backup ini.',
        self::TAMPERED => 'Isi backup tidak utuh atau sudah diubah.',
        self::TRUNCATED => 'Berkas backup terpotong atau belum selesai tersalin.',
        self::UNSAFE_MEMBER => 'Backup berisi berkas yang tidak diizinkan.',
        self::TOO_LARGE => 'Isi backup melebihi batas ukuran yang aman.',
        self::CHECKSUM => 'Checksum isi backup tidak cocok.',
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($reason.($detail !== '' ? ': '.$detail : ''));
    }

    public function userMessage(): string
    {
        return self::MESSAGES[$this->reason] ?? self::MESSAGES[self::FORMAT];
    }
}
