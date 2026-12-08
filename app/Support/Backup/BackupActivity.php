<?php

namespace App\Support\Backup;

use App\Models\BackupRun;

/**
 * Whether a backup or a recovery is queued or running (docs/09 §6.3, §9): the web app starts none while
 * one is, and the screen shows the progress. The recovery requests join this check in the recovery slice.
 */
final class BackupActivity
{
    /** The oldest backup run that is QUEUED or RUNNING. */
    public static function current(): ?BackupRun
    {
        return BackupRun::query()->whereIn('status', [BackupRun::QUEUED, BackupRun::RUNNING])->orderBy('id')->first();
    }

    public static function busy(): bool
    {
        return self::current() !== null;
    }
}
