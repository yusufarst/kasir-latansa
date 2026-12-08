<?php

namespace App\Support\Backup;

/** A backup that cannot go on, with the reason code stored on the run (docs/09 §6.3). */
final class BackupFailure extends \RuntimeException
{
    public const NO_KEY = 'NO_KEY';

    public const DISK_LOW = 'DISK_LOW';

    public const LOCK_TIMEOUT = 'LOCK_TIMEOUT';

    public const DUMP_FAILED = 'DUMP_FAILED';

    public const WRITE_FAILED = 'WRITE_FAILED';

    public const VERIFY_FAILED = 'VERIFY_FAILED';

    public const WORKER_RESTART = 'WORKER_RESTART';

    public const UNEXPECTED = 'UNEXPECTED';

    public function __construct(public readonly string $reason, public readonly string $detail = '')
    {
        parent::__construct($reason.($detail !== '' ? ': '.$detail : ''));
    }
}
