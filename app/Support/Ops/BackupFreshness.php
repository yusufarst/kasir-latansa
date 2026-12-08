<?php

namespace App\Support\Ops;

/**
 * Answers whether a verified backup of the live database exists that is not older than the given
 * number of minutes (docs/09 §5, §6). kasir:migrate asks it before it changes a production schema.
 */
interface BackupFreshness
{
    public function hasVerifiedBackupWithin(int $minutes): bool;
}
