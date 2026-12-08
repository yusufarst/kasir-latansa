<?php

namespace App\Support\Backup;

use App\Models\BackupRun;
use App\Models\RecoveryRequest;

/**
 * Whether a backup or a recovery is queued or running (docs/09 §6.3, §9): the web app starts none while
 * one is, and the screen shows the progress. A recovery request holds the slot from the moment it is made
 * until it is finished, cancelled or expired.
 */
final class BackupActivity
{
    /** The oldest backup run that is QUEUED or RUNNING. */
    public static function current(): ?BackupRun
    {
        return BackupRun::query()->whereIn('status', [BackupRun::QUEUED, BackupRun::RUNNING])->orderBy('id')->first();
    }

    /** The recovery request that holds the slot (QUEUED up to RUNNING), without its sealed key. */
    public static function recovery(): ?RecoveryRequest
    {
        return RecoveryRequest::query()->safe()->whereIn('status', RecoveryRequest::ACTIVE)->orderBy('id')->first();
    }

    public static function busy(): bool
    {
        return self::current() !== null || self::recovery() !== null;
    }
}
