<?php

namespace App\Support\Ops;

use App\Models\BackupRun;
use Illuminate\Support\Facades\DB;

/**
 * BackupFreshness from the backup engine's own record (docs/09 §5 step 7, §6.3): a run is VERIFIED
 * only after its dump was read back and the written package re-hashed, and retention marks a run
 * PRUNED before it removes the file, so a VERIFIED row newer than the window stands for a package
 * on disk. The age is measured on the database clock, the same clock that wrote finished_at.
 */
final class VerifiedBackups implements BackupFreshness
{
    public function hasVerifiedBackupWithin(int $minutes): bool
    {
        if ($minutes < 1) {
            return false;
        }

        return DB::table('backup_runs')
            ->where('status', BackupRun::VERIFIED)
            ->whereRaw('finished_at >= now() - make_interval(mins => ?)', [$minutes])
            ->exists();
    }
}
